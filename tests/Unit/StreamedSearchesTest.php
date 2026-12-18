<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Agent\GatewayPlatform;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\FoundSources;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\StreamedSearches;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\WebSource;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\VertexAi\Gemini\ResultConverter;
use Symfony\AI\Platform\Bridge\VertexAi\ModelCatalog;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class StreamedSearchesTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    public function testAGeminiAnswerThatMaySearchTheWebIsGivenLiveAndItsSearchesAreStillCounted(): void
    {
        $log = new InMemoryCallLog();
        $platform = new GatewayPlatform($this->gateway($log));

        $result = $platform->invoke('ignoré', new MessageBag(Message::ofUser('Quel temps demain ?')), [
            GatewayPlatform::PURPOSE => TestPurpose::Chat,
            GatewayPlatform::CAPABILITIES => [Capability::WebSearch],
            'stream' => true,
        ])->getResult();

        self::assertInstanceOf(StreamResult::class, $result);
        $text = '';

        foreach ($result->getContent() as $delta) {
            if ($delta instanceof TextDelta) {
                $text .= $delta->getText();
            }
        }

        self::assertSame('Il fera beau.', $text);
        self::assertTrue($this->sent[0]['stream'] ?? false, 'la réponse part en flux');
        self::assertTrue($this->sent[0]['server_tools']['google_search'] ?? false);
        $record = $log->records()[0];
        self::assertSame(2, $record->searches, 'une requête nommée dans deux morceaux se compte une fois');
        self::assertSame(1_000_000 * 1 + 20_000, $record->costMicros, 'mille tokens à un dollar, et deux recherches à dix dollars les mille');
    }

    public function testThePagesGeminiFoundWhileAnsweringLiveAreKeptForTheAnswerAndOnlyTheSafeOnes(): void
    {
        $found = new FoundSources();
        $platform = new GatewayPlatform($this->gateway(new InMemoryCallLog(), $found));

        $result = $platform->invoke('ignoré', new MessageBag(Message::ofUser('Quel temps demain ?')), [
            GatewayPlatform::PURPOSE => TestPurpose::Chat,
            GatewayPlatform::CAPABILITIES => [Capability::WebSearch],
            GatewayPlatform::CONTEXT => new CallContext(run: 'r1'),
            'stream' => true,
        ])->getResult();

        self::assertInstanceOf(StreamResult::class, $result);
        iterator_to_array($result->getContent(), false);

        self::assertSame([['url' => 'https://meteo.exemple.fr/demain', 'title' => 'Météo de demain']], array_map(static fn (WebSource $source): array => $source->toArray(), $found->take('r1')));
        self::assertSame([], $found->take('r1'), 'une fois reprises, elles s\'oublient');
    }

    private function gateway(InMemoryCallLog $log, ?FoundSources $found = null): Gateway
    {
        $client = new class($this->sent) implements ModelClientInterface {
            /**
             * @param list<array<string, mixed>> $sent
             */
            public function __construct(private array &$sent)
            {
            }

            public function supports(Model $model): bool
            {
                return true;
            }

            public function request(Model $model, array|string $payload, array $options = []): RawResultInterface
            {
                $this->sent[] = $options;
                $response = (new MockHttpClient(new MockResponse('')))->request('POST', 'https://vertex.test');

                return new InMemoryRawResult(dataStream: [
                    ['candidates' => [['content' => ['parts' => [['text' => 'Il fera ']]], 'groundingMetadata' => ['webSearchQueries' => ['météo demain']]]]],
                    ['candidates' => [['content' => ['parts' => [['text' => 'beau.']]], 'finishReason' => 'STOP', 'groundingMetadata' => ['webSearchQueries' => ['météo demain', 'pluie demain'], 'groundingChunks' => [['web' => ['uri' => 'https://meteo.exemple.fr/demain', 'title' => 'Météo de demain']], ['web' => ['uri' => 'http://192.168.0.1/', 'title' => 'Box']]]]]], 'usageMetadata' => ['promptTokenCount' => 1_000_000, 'candidatesTokenCount' => 0, 'totalTokenCount' => 1_000_000]],
                ], object: $response);
            }
        };

        $events = new EventDispatcher();
        $events->addListener(ResultEvent::class, new StreamedSearches(), StreamedSearches::PRIORITY);
        $vertex = new Platform([new Provider('vertex', [$client], [new ResultConverter()], new ModelCatalog(), null, $events)], new CatalogBasedModelRouter());

        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'currency' => 'USD',
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'g'], 'standard' => ['model' => 'g'], 'strong' => ['model' => 'g']],
            'models' => ['g' => ['model' => 'gemini-2.5-flash', 'platform' => 'vertex', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0, 'search' => 10.0]]]],
        ])));
        $clock = new MockClock('2026-12-17 10:00:00');

        return new Gateway($store, new ServiceLocator(['vertex' => static fn (): PlatformInterface => $vertex]), new Ceilings($log, $clock), $log, $clock, found: $found);
    }
}
