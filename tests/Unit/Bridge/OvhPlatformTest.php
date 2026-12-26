<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Ovh\OvhPlatform;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\EmbeddingText;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\EmbeddingPurpose;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * La porte du paquet jusqu'au client HTTP, seul simulé : ce qu'il reçoit est ce qui partirait chez OVH.
 */
final class OvhPlatformTest extends TestCase
{
    /** @var list<array{url: string, headers: list<string>, raw: string, body: array<string, mixed>}> */
    private array $sent = [];

    private InMemoryCallLog $log;

    protected function setUp(): void
    {
        $this->log = new InMemoryCallLog();
    }

    public function testAQuestionLeavesForOvhWithTheKeyAndNoInternalOptionAndIsCountedInEuros(): void
    {
        $answer = $this->gateway()->ask(EmbeddingPurpose::Sorting, new MessageBag(Message::ofUser('Bonjour')), [
            'max_tokens' => 200,
            Gateway::CACHED => true,
            Gateway::MAX_SEARCHES => 2,
        ]);

        self::assertSame('ok', $answer->getContent());
        self::assertSame('https://oai.endpoints.kepler.ai.cloud.ovh.net/v1/chat/completions', $this->sent[0]['url']);
        self::assertContains('Authorization: Bearer cle-de-test', $this->sent[0]['headers']);
        self::assertSame('gpt-oss-120b', $this->sent[0]['body']['model']);
        self::assertSame(200, $this->sent[0]['body']['max_tokens']);
        self::assertStringNotContainsString('synapse', $this->sent[0]['raw']);

        // Un million de tokens envoyés à 0,08 €, un million écrits à 0,40 €.
        self::assertSame(480_000, $this->log->records()[0]->costMicros);
        self::assertSame(Currency::Eur, $this->log->records()[0]->currency);
        self::assertSame('eu', $this->log->records()[0]->region);
    }

    public function testAToolThatExpectsNothingStillSaysItsParametersToOvh(): void
    {
        $empty = new Tool(new ExecutionReference(self::class), 'list_services', 'Dit l\'état des services.');
        $full = new Tool(new ExecutionReference(self::class), 'find', 'Cherche.', ['type' => 'object', 'properties' => ['q' => ['type' => 'string', 'description' => 'Les mots.']], 'required' => ['q'], 'additionalProperties' => false]);

        $this->gateway()->ask(EmbeddingPurpose::Sorting, new MessageBag(Message::ofUser('Bonjour')), ['tools' => [$empty, $full]]);

        self::assertStringContainsString('"parameters":{"type":"object","properties":{}}', $this->sent[0]['raw']);
        self::assertSame(['q'], $this->sent[0]['body']['tools'][1]['function']['parameters']['required']);
    }

    public function testAModelOfOvhTheCatalogueDoesNotKnowIsServedAnyway(): void
    {
        $asked = null;
        $platform = new OvhPlatform('cle-de-test', new MockHttpClient(static function (string $method, string $url, array $options) use (&$asked): JsonMockResponse {
            $asked = [$url, json_decode((string) $options['body'], true)['model'] ?? null];

            return new JsonMockResponse(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']]]);
        }));

        self::assertSame('ok', $platform->invoke('modele-a-venir', new MessageBag(Message::ofUser('Bonjour')))->getResult()->getContent());
        self::assertSame([OvhPlatform::ADDRESS.'/v1/chat/completions', 'modele-a-venir'], $asked);
    }

    public function testAStreamedAnswerOfOvhKeepsTheReasoningApart(): void
    {
        $chunks = [
            ['choices' => [['delta' => ['reasoning' => 'Je réfléchis.'], 'finish_reason' => null]]],
            ['choices' => [['delta' => ['content' => 'Bonjour'], 'finish_reason' => null]]],
            ['choices' => [['delta' => ['content' => ' !'], 'finish_reason' => 'stop']]],
        ];
        $body = implode('', array_map(static fn (array $chunk): string => 'data: '.json_encode($chunk, \JSON_THROW_ON_ERROR)."\n\n", $chunks))."data: [DONE]\n\n";
        $platform = new OvhPlatform('cle-de-test', new MockHttpClient(new MockResponse($body, ['response_headers' => ['content-type' => 'text/event-stream']])));
        $text = '';

        foreach ($platform->invoke('gpt-oss-120b', new MessageBag(Message::ofUser('Bonjour')), ['stream' => true])->asStream() as $delta) {
            $text .= $delta instanceof TextDelta ? $delta->getText() : '';
        }

        self::assertSame('Bonjour !', $text);
    }

    public function testTheEmbeddingsOfOvhLeaveWithoutTitlesNorTasksInBatchesItAccepts(): void
    {
        $texts = array_map(static fn (int $index): EmbeddingText => new EmbeddingText('Morceau '.$index, 'Titre caché'), range(1, 60));

        $result = $this->gateway()->embed(EmbeddingPurpose::Memory, $texts, dimensions: 1024, context: new CallContext('compte-7'));

        self::assertSame('https://oai.endpoints.kepler.ai.cloud.ovh.net/v1/embeddings', $this->sent[0]['url']);
        self::assertSame([25, 25, 10], array_map(static fn (array $call): int => \count($call['body']['input']), $this->sent));

        foreach ($this->sent as $call) {
            self::assertSame(['input', 'model'], self::sortedKeys($call['body']), 'rien d\'autre ne part que le modèle et les textes');
        }

        self::assertCount(60, $result->vectors);
        self::assertSame(1024, $result->dimensions());
        self::assertSame('bge-m3', $result->model);
        self::assertSame(Currency::Eur, $result->cost->currency);
        // Trois appels d'un million de tokens, à 0,01 € le million.
        self::assertSame(30_000, $result->cost->micros);
    }

    public function testAnEmbeddingLengthOvhCannotGiveNeverLeaves(): void
    {
        foreach ([512, 3072] as $length) {
            try {
                $this->gateway()->embed(EmbeddingPurpose::Memory, ['Bonjour'], dimensions: $length);
                self::fail('Une longueur de '.$length.' ne part pas.');
            } catch (\InvalidArgumentException $refused) {
                self::assertStringContainsString('bge-m3', $refused->getMessage());
            }
        }

        self::assertSame([], $this->sent);
    }

    private function gateway(): Gateway
    {
        $clock = new MockClock('2026-12-26 10:00:00');
        $http = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $raw = (string) $options['body'];
            $body = json_decode($raw, true);
            \assert(\is_array($body));
            $this->sent[] = ['url' => $url, 'headers' => array_values($options['headers']), 'raw' => $raw, 'body' => $body];

            return str_ends_with($url, '/embeddings')
                ? new JsonMockResponse(['data' => array_map(static fn (): array => ['embedding' => array_fill(0, 1024, 0.5)], $body['input']), 'usage' => ['prompt_tokens' => 1_000_000, 'total_tokens' => 1_000_000]])
                : new JsonMockResponse(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1_000_000, 'completion_tokens' => 1_000_000]]);
        });
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $clock->now(), 'test', null, SettingsSchema::normalize([
            'currency' => 'EUR',
            'roles' => ['light' => ['model' => 'gpt-oss-120b'], 'embedding' => ['model' => 'bge-m3']],
            'models' => array_map(static fn (string $id): ?array => KnownModels::find($id)?->entry(KnownModels::OVH_PLATFORM), ['gpt-oss-120b' => 'gpt-oss-120b', 'bge-m3' => 'bge-m3']),
        ])));

        return new Gateway(
            $store,
            new ServiceLocator([KnownModels::OVH_PLATFORM => static fn (): OvhPlatform => new OvhPlatform('cle-de-test', $http)]),
            new Ceilings($this->log, $clock),
            $this->log,
            $clock,
            new NullLogger(),
        );
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private static function sortedKeys(array $body): array
    {
        $keys = array_keys($body);
        sort($keys);

        return $keys;
    }
}
