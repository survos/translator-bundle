<?php

declare(strict_types=1);

namespace Survos\TranslatorBundle\Engine;

use Psr\Cache\CacheItemPoolInterface;
use Survos\TranslatorBundle\Contract\TranslatorEngineInterface;
use Survos\TranslatorBundle\Exception\EngineHttpException;
use Survos\TranslatorBundle\Model\EngineCapabilities;
use Survos\TranslatorBundle\Model\LanguageDetectionResult;
use Survos\TranslatorBundle\Model\TranslationBatchRequest;
use Survos\TranslatorBundle\Model\TranslationBatchResult;
use Survos\TranslatorBundle\Model\TranslationRequest;
use Survos\TranslatorBundle\Model\TranslationResult;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lecto Translation API (https://lecto.ai/docs, spec: github.com/lecto-ai/docs/swagger.yaml).
 *
 *   POST /v2/translate/text  {texts: [], to: [], from?, context?, notes?, formality?, dictionaries?}
 *                            ->  {from, translated_characters, translations: [{to, translated: []}]}
 *   POST /v1/detect/text     {texts: []}                 ->  {detected_languages: []}
 *
 * Every plan caps the characters per request (1000 on pay-as-you-go up to 7500 on Business), so
 * translateBatch() packs texts into as few requests as that cap allows instead of sending one
 * request per text or one oversized request the API would reject. A single text longer than the
 * cap is sent on its own and the API decides.
 *
 *   POST /v1/translate/text  {texts: [], to: [], from?}  ->  same response shape as v2
 *
 * Two APIs, chosen per configured engine (`api`):
 * - v2 (default): LLM-backed and context-aware; pass context, notes (one per text), formality and
 *   dictionaries through the request's `extra`. Bills a fixed 100 characters per request on top of the
 *   text, so packing batches matters. Meant for short strings such as facet labels: when `v2MaxChars`
 *   is set, a longer text is sent through v1 instead, in the same batch, and merged back in order.
 * - v1: plain machine translation, no per-request surcharge; for long text such as descriptions.
 *   v2-only extras are not sent to it.
 *
 * 429/5xx retries happen in the scoped HttpClient (RateLimitAwareRetryStrategy), not here.
 */
final readonly class LectoEngine implements TranslatorEngineInterface
{
    public const DEFAULT_BASE_URI = 'https://api.lecto.ai';
    public const API_V1 = 'v1';
    public const API_V2 = 'v2';

    /** Characters per request for each plan on lecto.ai/pricing (Nov 2026). */
    public const PLAN_MAX_CHARS = [
        'payg' => 1000,
        'flexible' => 1000,
        'sandbox' => 2000,
        'growth' => 5000,
        'business' => 7500,
    ];

    /**
     * The languages Lecto translates, each both as source and target (GET /v1/translate/languages,
     * 2026-11-30: 91 codes, every one support_source and support_target).
     */
    public const LANGUAGES = [
        'af', 'am', 'ar', 'az', 'be', 'bg', 'bn', 'bs', 'ca', 'ceb', 'cs', 'cy', 'da', 'de', 'el', 'en', 'es', 'et', 'fa',
        'fi', 'fr', 'fy', 'ga', 'gd', 'gl', 'gu', 'ha', 'he', 'hi', 'hr', 'ht', 'hu', 'hy', 'id', 'ig', 'is', 'it', 'ja',
        'ka', 'kk', 'km', 'kn', 'ko', 'lb', 'lo', 'lt', 'lv', 'mg', 'mk', 'ml', 'mn', 'mr', 'ms', 'my', 'ne', 'nl', 'no',
        'or', 'pa', 'pl', 'ps', 'pt', 'pt-BR', 'pt-PT', 'ro', 'ru', 'sd', 'si', 'sk', 'sl', 'so', 'sq', 'sr', 'su', 'sv',
        'sw', 'ta', 'th', 'tl', 'tr', 'uk', 'ur', 'uz', 'vi', 'xh', 'yi', 'yo', 'zh', 'zh-CN', 'zh-TW', 'zu',
    ];

    private int $maxCharsPerRequest;

    public function __construct(
        private HttpClientInterface $client, // scoped client, base_uri https://api.lecto.ai
        private string $name,
        private ?string $apiKey = null,
        private ?CacheItemPoolInterface $cache = null,
        private int $defaultTtl = 0,
        private string $baseUriForKey = '',
        ?string $plan = null,
        private string $api = self::API_V2,
        /** v2 only: texts longer than this go through v1 instead. Null sends everything through v2. */
        private ?int $v2MaxChars = null,
    ) {
        $this->maxCharsPerRequest = self::PLAN_MAX_CHARS[strtolower((string) $plan)] ?? self::PLAN_MAX_CHARS['payg'];
        if (!\in_array($api, [self::API_V1, self::API_V2], true)) {
            throw new \InvalidArgumentException(sprintf('Lecto api must be "v1" or "v2", got "%s".', $api));
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function capabilities(): EngineCapabilities
    {
        return new EngineCapabilities(
            supportsGlossary: false, // per-request glossaries only, via extra['dictionaries'] (v2); no stored glossary ids
            supportsHtml: true,
            maxCharsPerRequest: $this->maxCharsPerRequest,
            meta: ['multiTarget' => true, 'languagePairs' => self::languagePairs()],
        );
    }

    /**
     * Every supported language to every other, lowercase (how apps such as lingua compare codes; lang()
     * restores the region case for the API).
     *
     * @return array<string, list<string>>
     */
    public static function languagePairs(): array
    {
        $codes = array_map('strtolower', self::LANGUAGES);
        $pairs = [];
        foreach ($codes as $source) {
            $pairs[$source] = array_values(array_diff($codes, [$source]));
        }

        return $pairs;
    }

    public function translate(TranslationRequest $req): TranslationResult
    {
        $result = $this->translateBatch(new TranslationBatchRequest(
            texts: [$req->text],
            source: $req->source,
            target: $req->target,
            html: $req->html,
            extra: $req->extra,
        ));

        return new TranslationResult(
            translatedText: $result->translatedTexts[0] ?? '',
            detectedSource: $result->detectedSource,
            meta: $result->meta,
        );
    }

    public function translateBatch(TranslationBatchRequest $req): TranslationBatchResult
    {
        $texts = array_values($req->texts);
        if ([] === $texts) {
            return new TranslationBatchResult([], $req->source, ['engine' => $this->name, 'requests' => 0]);
        }

        $extra = $req->extra;
        // notes[] is parallel to texts, so it must be split along the same chunk boundaries.
        $notes = isset($extra['notes']) && \is_array($extra['notes']) ? array_values($extra['notes']) : null;
        unset($extra['notes']);

        // Route each text, keeping its position: v1 engines send everything through v1; v2 engines
        // send what fits through v2 and the long tail through v1.
        $routes = [self::API_V1 => [], self::API_V2 => []];
        foreach ($texts as $i => $text) {
            $fitsV2 = null === $this->v2MaxChars || mb_strlen($text) <= $this->v2MaxChars;
            $api = self::API_V2 === $this->api && $fitsV2 ? self::API_V2 : self::API_V1;
            $routes[$api][$i] = $text;
        }

        $translated = [];
        $characters = 0;
        $detected = null;
        $requests = [self::API_V1 => 0, self::API_V2 => 0];
        foreach ($routes as $api => $routed) {
            if ([] === $routed) {
                continue;
            }
            $positions = array_keys($routed);
            foreach ($this->chunk(array_values($routed)) as [$offset, $chunk]) {
                $body = ['texts' => $chunk, 'to' => [self::lang($req->target)]];
                if ('' !== $req->source && 'auto' !== strtolower($req->source)) {
                    $body['from'] = self::lang($req->source);
                }
                if (self::API_V2 === $api) {
                    if (null !== $notes) {
                        $body['notes'] = array_map(static fn (int $p) => $notes[$p] ?? '', array_slice($positions, $offset, \count($chunk)));
                    }
                    $body += $extra;
                }

                $data = $this->cached('/'.$api.'/translate/text', $body);
                ++$requests[$api];

                $list = $data['translations'][0]['translated'] ?? null;
                if (!\is_array($list) || \count($list) !== \count($chunk)) {
                    throw new EngineHttpException(502, sprintf('Lecto %s returned %d translations for %d texts.', $api, \is_array($list) ? \count($list) : 0, \count($chunk)));
                }
                foreach (array_values($list) as $k => $t) {
                    $translated[$positions[$offset + $k]] = (string) $t;
                }
                $characters += (int) ($data['translated_characters'] ?? 0);
                $detected ??= isset($data['from']) ? (string) $data['from'] : null;
            }
        }
        ksort($translated);

        return new TranslationBatchResult(
            translatedTexts: array_values($translated),
            detectedSource: $detected ?? $req->source,
            meta: [
                'engine' => $this->name,
                'api' => $this->api,
                'translated_characters' => $characters,
                'requests' => $requests[self::API_V1] + $requests[self::API_V2],
                'requests_v1' => $requests[self::API_V1],
                'requests_v2' => $requests[self::API_V2],
            ],
        );
    }

    public function detect(string $text): LanguageDetectionResult
    {
        $data = $this->cached('/v1/detect/text', ['texts' => [$text]]);

        return new LanguageDetectionResult(
            language: (string) ($data['detected_languages'][0] ?? 'und'),
            confidence: 0.0, // Lecto does not return a confidence
            meta: ['engine' => $this->name],
        );
    }

    /**
     * Packs texts, in order, into chunks whose total length stays under the plan's cap.
     *
     * @param list<string> $texts
     *
     * @return iterable<array{int, list<string>}> [offset into $texts, chunk]
     */
    private function chunk(array $texts): iterable
    {
        $chunk = [];
        $size = 0;
        $offset = 0;
        foreach ($texts as $i => $text) {
            $len = mb_strlen($text);
            if ([] !== $chunk && $size + $len > $this->maxCharsPerRequest) {
                yield [$offset, $chunk];
                $chunk = [];
                $size = 0;
                $offset = $i;
            }
            $chunk[] = $text;
            $size += $len;
        }
        if ([] !== $chunk) {
            yield [$offset, $chunk];
        }
    }

    /** Lecto wants ISO-639-1 or BCP-47 with a hyphen: en, pt-BR, zh-TW. */
    private static function lang(string $code): string
    {
        $parts = explode('-', str_replace('_', '-', trim($code)), 2);
        $parts[0] = strtolower($parts[0]);

        return implode('-', $parts);
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        if (null === $this->apiKey || '' === $this->apiKey) {
            return [];
        }
        // The same API is sold through RapidAPI under a different host and header.
        if (str_contains($this->baseUriForKey, 'rapidapi.com')) {
            return [
                'X-RapidAPI-Key' => $this->apiKey,
                'X-RapidAPI-Host' => (string) parse_url($this->baseUriForKey, \PHP_URL_HOST),
            ];
        }

        return ['X-API-Key' => $this->apiKey];
    }

    /**
     * @param array<string,mixed> $body
     *
     * @return array<mixed>
     */
    private function cached(string $path, array $body): array
    {
        if (!$this->cache instanceof CacheItemPoolInterface) {
            return $this->post($path, $body);
        }
        $key = 'survos.translator.lecto.'.hash('xxh3', json_encode([$this->name, $this->baseUriForKey, $path, $body], \JSON_THROW_ON_ERROR));
        $item = $this->cache->getItem($key);
        if ($item->isHit() && \is_array($value = $item->get())) {
            return $value;
        }
        $data = $this->post($path, $body);
        $item->set($data);
        if ($this->defaultTtl > 0) {
            $item->expiresAfter($this->defaultTtl);
        }
        $this->cache->save($item);

        return $data;
    }

    /**
     * @param array<string,mixed> $body
     *
     * @return array<mixed>
     */
    private function post(string $path, array $body): array
    {
        $resp = $this->client->request('POST', $path, [
            'headers' => $this->headers() + ['Accept' => 'application/json'],
            'json' => $body,
        ]);
        $status = $resp->getStatusCode();
        if ($status >= 400) {
            $retryAfter = $resp->getHeaders(false)['retry-after'][0] ?? null;
            throw new EngineHttpException($status, $resp->getContent(false), is_numeric($retryAfter) ? max(1, (int) $retryAfter) : null);
        }

        return $resp->toArray();
    }
}
