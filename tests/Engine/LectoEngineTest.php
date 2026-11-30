<?php

declare(strict_types=1);

namespace Survos\TranslatorBundle\Tests\Engine;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Survos\TranslatorBundle\Engine\LectoEngine;
use Survos\TranslatorBundle\Exception\EngineHttpException;
use Survos\TranslatorBundle\Model\TranslationBatchRequest;
use Survos\TranslatorBundle\Model\TranslationRequest;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class LectoEngineTest extends TestCase
{
    /** Echoes each text back upper-cased, the way Lecto shapes its response. */
    private static function echoServer(array &$calls): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $body = json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR);
            $calls[] = ['url' => $url, 'body' => $body, 'headers' => $options['headers']];

            return new MockResponse(json_encode([
                'from' => $body['from'] ?? 'auto',
                'translated_characters' => array_sum(array_map('mb_strlen', $body['texts'])),
                'translations' => [['to' => $body['to'][0], 'translated' => array_map('strtoupper', $body['texts'])]],
            ]));
        }, 'https://api.lecto.ai');
    }

    #[Test]
    public function translateSendsLectoShapeWithApiKey(): void
    {
        $calls = [];
        $engine = new LectoEngine(self::echoServer($calls), 'lecto', 'k3y');
        $result = $engine->translate(new TranslationRequest(text: 'hola', source: 'es', target: 'pt_BR'));

        self::assertSame('HOLA', $result->translatedText);
        self::assertSame('es', $result->detectedSource);
        self::assertSame('https://api.lecto.ai/v2/translate/text', $calls[0]['url']);
        self::assertSame(['texts' => ['hola'], 'to' => ['pt-BR'], 'from' => 'es'], $calls[0]['body']);
        self::assertContains('X-API-Key: k3y', $calls[0]['headers']);
    }

    #[Test]
    public function autoSourceOmitsFrom(): void
    {
        $calls = [];
        $engine = new LectoEngine(self::echoServer($calls), 'lecto');
        $result = $engine->translate(new TranslationRequest(text: 'hola', source: 'auto', target: 'en'));

        self::assertArrayNotHasKey('from', $calls[0]['body']);
        self::assertSame('auto', $result->detectedSource);
    }

    #[Test]
    public function batchIsPackedUnderThePlanCharacterCapAndKeepsOrder(): void
    {
        $calls = [];
        $engine = new LectoEngine(self::echoServer($calls), 'lecto', plan: 'payg'); // 1000 chars per request
        $texts = [str_repeat('a', 600), str_repeat('b', 300), str_repeat('c', 200), 'd', str_repeat('e', 1500)];

        $result = $engine->translateBatch(new TranslationBatchRequest($texts, 'en', 'es'));

        self::assertSame(array_map('strtoupper', $texts), $result->translatedTexts);
        self::assertSame([[$texts[0], $texts[1]], [$texts[2], $texts[3]], [$texts[4]]], array_column(array_column($calls, 'body'), 'texts'));
        self::assertSame(3, $result->meta['requests']);
        self::assertSame(2601, $result->meta['translated_characters']);
    }

    #[Test]
    public function largerPlanSendsTheSameBatchInOneRequest(): void
    {
        $calls = [];
        $engine = new LectoEngine(self::echoServer($calls), 'lecto', plan: 'business');
        $engine->translateBatch(new TranslationBatchRequest([str_repeat('a', 600), str_repeat('b', 300), str_repeat('c', 200)], 'en', 'es'));

        self::assertCount(1, $calls);
        self::assertSame(7500, $engine->capabilities()->maxCharsPerRequest);
    }

    #[Test]
    public function v2FieldsPassThroughAndNotesFollowTheChunks(): void
    {
        $calls = [];
        $engine = new LectoEngine(self::echoServer($calls), 'lecto', plan: 'payg');
        $engine->translateBatch(new TranslationBatchRequest(
            texts: [str_repeat('a', 995), 'Checkout'],
            source: 'en',
            target: 'de',
            extra: ['context' => 'shop', 'notes' => ['long text', 'button']],
        ));

        self::assertCount(2, $calls);
        self::assertSame('https://api.lecto.ai/v2/translate/text', $calls[0]['url']);
        self::assertSame(['long text'], $calls[0]['body']['notes']);
        self::assertSame(['button'], $calls[1]['body']['notes']);
        self::assertSame('shop', $calls[1]['body']['context']);
    }

    #[Test]
    public function detectReadsFirstDetectedLanguage(): void
    {
        $mock = new MockHttpClient(new MockResponse(json_encode(['detected_languages' => ['de'], 'original_characters' => 10])), 'https://api.lecto.ai');
        $result = (new LectoEngine($mock, 'lecto'))->detect('Hallo Welt');

        self::assertSame('de', $result->language);
    }

    #[Test]
    public function rateLimitBecomesEngineHttpExceptionWithRetryAfter(): void
    {
        $mock = new MockHttpClient(new MockResponse('{"status":429}', ['http_code' => 429, 'response_headers' => ['retry-after' => '7']]), 'https://api.lecto.ai');

        try {
            (new LectoEngine($mock, 'lecto'))->translate(new TranslationRequest('hola', 'es', 'en'));
            self::fail('expected EngineHttpException');
        } catch (EngineHttpException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame(7, $e->retryAfter);
        }
    }

    #[Test]
    public function rapidApiHostUsesRapidApiHeaders(): void
    {
        $calls = [];
        $engine = new LectoEngine(self::echoServer($calls), 'lecto', 'k3y', baseUriForKey: 'https://lecto-translation.p.rapidapi.com');
        $engine->translate(new TranslationRequest('hola', 'es', 'en'));

        self::assertContains('X-RapidAPI-Key: k3y', $calls[0]['headers']);
        self::assertContains('X-RapidAPI-Host: lecto-translation.p.rapidapi.com', $calls[0]['headers']);
    }

    #[Test]
    public function capabilitiesListEveryLanguagePairForApps(): void
    {
        $pairs = (new LectoEngine(new MockHttpClient(), 'lecto'))->capabilities()->meta['languagePairs'];

        self::assertCount(91, $pairs);
        self::assertContains('en', $pairs['es']);
        self::assertContains('pt-br', $pairs['en'], 'lowercase, as apps compare codes');
        self::assertNotContains('es', $pairs['es'], 'no pair to itself');
    }
}
