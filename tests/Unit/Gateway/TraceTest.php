<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Gateway;

use ArnaudMoncondhuy\Synapse\Bridge\Http\TracingHttpClient;
use ArnaudMoncondhuy\Synapse\CallTrace;
use ArnaudMoncondhuy\Synapse\CallTraces;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\TraceDraft;
use ArnaudMoncondhuy\Synapse\Gateway\Tracer;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\SecretMask;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallTraces;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TraceTest extends TestCase
{
    private MockClock $clock;

    private InMemoryCallLog $log;

    private InMemoryCallTraces $traces;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-18 10:00:00');
        $this->log = new InMemoryCallLog();
        $this->traces = new InMemoryCallTraces();
    }

    public function testEveryCallLeavesATraceOfWhatLeftAndWhatCameBackUnderItsLineInTheLog(): void
    {
        $tool = new Tool(new ExecutionReference(self::class, 'lookUp'), 'look_up', 'Cherche une fiche par son numéro.', ['type' => 'object', 'properties' => ['ref' => ['type' => 'string', 'description' => 'Le numéro de la fiche.']], 'required' => ['ref'], 'additionalProperties' => false]);

        $this->gateway(new Tracer($this->traces, $this->clock, 7))->ask(
            TestPurpose::Sorting,
            new MessageBag(Message::forSystem('Tu ranges des fiches.'), Message::ofUser('Où est la fiche 12 ?')),
            ['tools' => [$tool]],
        );

        $trace = $this->onlyTrace();
        self::assertSame($this->log->last()?->id, $trace->callId);
        self::assertStringStartsWith('Tu ranges des fiches.', (string) $trace->system);
        self::assertSame([['role' => 'user', 'text' => 'Où est la fiche 12 ?', 'files' => 0, 'tool' => null]], $trace->messages);
        self::assertSame('look_up', $trace->tools[0]['name']);
        self::assertSame('Bonjour', $trace->answer);
    }

    public function testATraceMasksSecretsAndKeepsOnlyTheSizeOfAFile(): void
    {
        $image = new Image((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true), 'image/png');

        $this->gateway(new Tracer($this->traces, $this->clock, 7))->ask(TestPurpose::Sorting, new MessageBag(Message::ofUser('Mon mot de passe : Zt8!kq2Lw', $image)));

        $message = $this->onlyTrace()->messages[0];
        self::assertSame(1, $message['files']);
        self::assertStringContainsString(SecretMask::MASK, $message['text']);
        self::assertStringNotContainsString('Zt8!kq2Lw', $message['text']);
    }

    public function testTheRawExchangeComesFromATracedHttpClientWithoutItsHeadersNorTheBytesOfItsFiles(): void
    {
        $tracer = new Tracer($this->traces, $this->clock, 7);
        $client = new TracingHttpClient(new MockHttpClient(new MockResponse('{"candidates":[{"finishReason":"STOP"}]}')), $tracer);
        $draft = new TraceDraft();
        $tracer->begin($draft, 'Bonjour', []);

        $client->request('POST', 'https://example.test/generate', [
            'headers' => ['Authorization' => 'Bearer secret-de-test'],
            'json' => ['contents' => [['inlineData' => ['data' => base64_encode(random_bytes(3000))]]]],
        ]);
        $tracer->finish('appel-1', $draft, Outcome::Answered, ['candidates' => [['finishReason' => 'STOP']]]);

        $trace = $this->traces->get('appel-1');
        self::assertNotNull($trace);
        self::assertStringContainsString('[fichier de', (string) $trace->request);
        self::assertStringNotContainsString('secret-de-test', (string) $trace->request);
        self::assertStringContainsString('finishReason', (string) $trace->response);
        self::assertSame('STOP', $trace->finish);
    }

    public function testALiveAnswerStaysReadableInItsTraceAndSaysWhyTheModelStopped(): void
    {
        $tracer = new Tracer($this->traces, $this->clock, 7);
        $events = "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-haiku-5-5\",\"usage\":{\"input_tokens\":12}}}\n\n"
            ."event: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"end_turn\"}}\n\n";
        $client = new TracingHttpClient(new MockHttpClient(new MockResponse($events)), $tracer);
        $draft = new TraceDraft();
        $tracer->begin($draft, 'Bonjour', []);

        $client->request('POST', 'https://example.test/messages', ['json' => ['stream' => true]])->getContent();
        $tracer->finish('appel-en-direct', $draft, Outcome::Answered, null);

        $trace = $this->traces->get('appel-en-direct');
        self::assertNotNull($trace);
        self::assertSame('end_turn', $trace->finish);
        self::assertStringContainsString('"model": "claude-haiku-5-5"', (string) $trace->response, 'chaque événement se lit, au lieu d\'être pris pour un secret');
    }

    public function testATraceIsErasedOnceItIsOlderThanTheDaysItIsKept(): void
    {
        $tracer = new Tracer($this->traces, $this->clock, 7);
        $this->trace($tracer, 'ancien');
        $this->clock->modify('+8 days');
        $this->trace($tracer, 'recent');

        self::assertNull($this->traces->get('ancien'));
        self::assertNotNull($this->traces->get('recent'));
    }

    public function testATraceThatCannotBeWrittenNeverStopsTheCall(): void
    {
        $broken = new class implements CallTraces {
            public function record(CallTrace $trace): void
            {
                throw new \RuntimeException('Base injoignable.');
            }

            public function get(string $callId): ?CallTrace
            {
                return null;
            }

            public function purge(\DateTimeImmutable $before): int
            {
                return 0;
            }
        };

        $result = $this->gateway(new Tracer($broken, $this->clock, 7))->ask(TestPurpose::Sorting, 'Bonjour');

        self::assertSame('Bonjour', $result->getContent());
        self::assertCount(1, $this->log->records());
    }

    private function trace(Tracer $tracer, string $id): void
    {
        $draft = new TraceDraft();
        $tracer->begin($draft, 'Bonjour', []);
        $tracer->finish($id, $draft, Outcome::Answered, null);
    }

    private function onlyTrace(): CallTrace
    {
        $all = $this->traces->all();
        self::assertCount(1, $all);

        return $all[0];
    }

    private function gateway(Tracer $tracer): Gateway
    {
        $client = new MockModelClient(static function (): TextResult {
            $result = new TextResult('Bonjour');
            $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 10, completionTokens: 2));

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $price = ['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 2.0];
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'mock-model'], 'standard' => ['model' => 'mock-model'], 'strong' => ['model' => 'mock-model']],
            'models' => ['mock-model' => ['platform' => 'mock', 'family' => 'claude', 'prices' => [$price]]],
        ])));

        return new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($this->log, $this->clock), $this->log, $this->clock, new NullLogger(), tracer: $tracer);
    }
}
