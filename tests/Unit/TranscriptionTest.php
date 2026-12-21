<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Agent\Transcriber;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\AbleTestPurpose;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * La transcription d'un son par la porte.
 */
final class TranscriptionTest extends TestCase
{
    private string $heard = '';

    /** @var list<array<string, mixed>|string> */
    private array $payloads = [];

    public function testASoundIsWrittenWordForWordThroughTheGatewayAndCountedUnderTheTranscriptionPurpose(): void
    {
        $this->heard = "  Rappelle-moi d'appeler le garage demain.  ";
        $log = new InMemoryCallLog();
        $transcriber = new Transcriber($this->gateway($log), AbleTestPurpose::Listen);

        $transcript = $transcriber->transcribe(new Audio('octets', 'audio/ogg'), new CallContext('anne'));

        self::assertNotNull($transcript);
        self::assertSame('Rappelle-moi d\'appeler le garage demain.', $transcript->text);
        self::assertSame('gemini-3.5-flash-lite', $transcript->model);
        self::assertSame([200, 12], [$transcript->inputTokens, $transcript->outputTokens]);
        self::assertSame(['listen'], array_map(static fn (CallRecord $record): string => $record->purpose, $log->records()), 'l\'appel se compte au journal sous l\'usage de la transcription');
        self::assertSame('anne', $log->records()[0]->account);
        self::assertStringContainsString('mot pour mot', (string) json_encode($this->payloads[0], \JSON_UNESCAPED_UNICODE), 'la consigne demande le texte exact');
    }

    public function testASoundThatSaysNothingGivesNoTranscript(): void
    {
        $transcriber = new Transcriber($this->gateway(new InMemoryCallLog()), AbleTestPurpose::Listen);

        $this->heard = '[rien]';
        self::assertNull($transcriber->transcribe(new Audio('octets', 'audio/ogg')));
        $this->heard = ' [Rien]. ';
        self::assertNull($transcriber->transcribe(new Audio('octets', 'audio/ogg')));
        $this->heard = '';
        self::assertNull($transcriber->transcribe(new Audio('octets', 'audio/ogg')));
    }

    private function gateway(InMemoryCallLog $log): Gateway
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'roles' => ['standard' => ['model' => 'gemini-3.5-flash-lite'], 'light' => ['model' => 'gemini-3.5-flash-lite'], 'strong' => ['model' => 'gemini-3.5-flash-lite']],
            'models' => ['gemini-3.5-flash-lite' => ['platform' => 'mock', 'family' => 'gemini', 'region' => 'eu', 'prices' => $price]],
        ])));
        $client = new MockModelClient(function (Model $model, array|string $payload): TextResult {
            $this->payloads[] = $payload;
            $result = new TextResult($this->heard);
            $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 200, completionTokens: 12));

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $clock = new MockClock('2026-12-21 10:00:00');

        return new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $clock), $log, $clock);
    }
}
