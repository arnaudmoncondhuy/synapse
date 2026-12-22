<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Anthropic\ClaudeCatalog;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\UnfinishedAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Ce que la porte fait des réponses de Claude, à travers le vrai pont de Symfony AI : seule la
 * réponse du fournisseur est simulée.
 */
final class ClaudeAnswersTest extends TestCase
{
    private const array FORMAT = ['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'tri', 'schema' => ['type' => 'object', 'properties' => ['titre' => ['type' => 'string']], 'required' => ['titre'], 'additionalProperties' => false], 'strict' => true]]];

    private MockClock $clock;

    private InMemoryCallLog $log;

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-22 10:00:00');
        $this->log = new InMemoryCallLog();
        $this->sent = [];
    }

    public function testAThoughtGoesBackOnlyBehindExactlyWhatItFollowed(): void
    {
        $gateway = $this->gateway([self::round('a'), self::round('b'), self::text('fini'), self::text('fini'), self::text('fini'), self::text('fini'), self::text('fini')]);
        $tools = ['tools' => [self::tool('lire', 'Lit une note.')]];
        $asked = new MessageBag(Message::forSystem('Aide.'), Message::ofUser('Lis mes notes'));

        $first = $asked->with(Message::ofAssistant($gateway->ask(TestPurpose::Research, $asked, $tools)))->with(Message::ofToolCall(new ToolCall('call-a', 'lire', ['n' => 1]), 'pain'));
        $second = $first->with(Message::ofAssistant($gateway->ask(TestPurpose::Research, $first, $tools)))->with(Message::ofToolCall(new ToolCall('call-b', 'lire', ['n' => 1]), 'lait'));
        $gateway->ask(TestPurpose::Research, $second, $tools);

        self::assertSame(['sig-a'], $this->thoughts(1));
        self::assertSame(['sig-a', 'sig-b'], $this->thoughts(2), 'un fil qui ne fait que s\'allonger garde toutes ses réflexions, texte vide compris');

        $gateway->ask(TestPurpose::Research, $second->withSystemMessage(Message::forSystem('Aide, autrement.')), $tools);
        self::assertSame([], $this->thoughts(3), 'une autre consigne');

        $gateway->ask(TestPurpose::Research, $second, ['tools' => [self::tool('lire', 'Lit une note, autrement.')]]);
        self::assertSame([], $this->thoughts(4), 'un autre outil');

        $gateway->ask(TestPurpose::Research, $second, [...$tools, 'max_tokens' => 3000, Gateway::NO_MORE_TOOLS => true]);
        self::assertSame(['sig-a', 'sig-b'], $this->thoughts(5), 'le plafond et l\'interdiction d\'appeler un outil n\'en font pas partie');

        $messages = $second->getMessages();
        $changed = $second->replace($messages[3]->getId(), Message::ofToolCall(new ToolCall('call-a', 'lire', ['n' => 1]), 'pain, changé'));
        $gateway->ask(TestPurpose::Research, $changed, $tools);
        self::assertSame(['sig-a'], $this->thoughts(6), 'seule la réflexion d\'avant le changement reste');
        self::assertSame('tool_use', $this->sent[6]['messages'][3]['content'][0]['type'], 'l\'appel d\'outil, lui, repart');
    }

    public function testAThoughtReceivedByAnotherProcessDoesNotGoBackAndAMessageOfThoughtsAloneIsLeftOut(): void
    {
        $gateway = $this->gateway([self::text('ok')]);
        $gateway->ask(TestPurpose::Research, new MessageBag(
            Message::ofUser('Bonjour'),
            Message::ofAssistant(new Thinking('', 'sig-ailleurs'), new Text('Bonjour.')),
            Message::ofUser('Encore'),
            Message::ofAssistant(new Thinking('', 'sig-seule')),
            Message::ofUser('Alors ?'),
        ));

        self::assertSame([], $this->thoughts(0));
        self::assertSame(['user', 'assistant', 'user', 'user'], array_column($this->sent[0]['messages'], 'role'));
    }

    public function testAThoughtReceivedInAStreamGoesBackTheSameWay(): void
    {
        $gateway = $this->gateway([self::stream([
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig-flux']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Bon']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'jour']],
            ['type' => 'content_block_stop', 'index' => 1],
        ], 'end_turn'), self::text('ok')]);
        $asked = new MessageBag(Message::ofUser('Bonjour'));
        $stream = $gateway->stream(TestPurpose::Research, $asked);
        $answer = $stream->getAssistantMessage();

        $gateway->ask(TestPurpose::Research, $asked->with($answer)->with(Message::ofUser('Encore')));

        self::assertSame(['sig-flux'], $this->thoughts(1));
    }

    public function testAModelThatThinksWithinABudgetReadsItsThoughtsAgainWhateverPrecedesThem(): void
    {
        $gateway = $this->gateway([self::text('ok')], 'claude-haiku-4-5');
        $gateway->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Bonjour'), Message::ofAssistant(new Thinking('je pense', 'sig'), new Text('Oui.')), Message::ofUser('Encore')));

        self::assertSame(['sig'], $this->thoughts(0));
    }

    public function testAnAnswerThatDidNotHoldTheImposedFormIsPaidAskedOnceMoreAndNeverReturned(): void
    {
        $gateway = $this->gateway([self::answer([['type' => 'text', 'text' => '{"titre": "Pa']], 'schema_enforcement_failed'), self::text('{"titre": "Pain"}')]);

        self::assertSame('{"titre": "Pain"}', self::textOf($gateway->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Trie')), self::FORMAT)));
        self::assertSame([Outcome::Unreadable, Outcome::Answered], array_map(static fn ($record): Outcome => $record->outcome, $this->log->records()));
        self::assertSame(30, $this->log->records()[0]->costMicros, 'la réponse perdue est payée');
    }

    public function testAfterASecondMissTheFallbackIsAskedThenTheFailureIsSaid(): void
    {
        $missed = static fn (): MockResponse => self::answer([], 'schema_enforcement_failed');
        $gateway = $this->gateway([$missed(), $missed(), self::text('{"titre": "Pain"}')]);
        $gateway->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Trie')), self::FORMAT);

        self::assertSame(['claude-opus-5-6', 'claude-opus-5-6', 'claude-sonnet-5-6'], array_column($this->sent, 'model'));

        $this->setUp();
        $failure = self::failureOf(fn () => $this->gateway([$missed(), $missed(), $missed()])->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Trie')), self::FORMAT));

        self::assertInstanceOf(UnfinishedAnswer::class, $failure);
        self::assertSame('schema_enforcement_failed', $failure->stopReason);
        self::assertCount(3, $this->sent, 'les essais sont comptés');
    }

    public function testALostAnswerCountsAgainstTheCeilingsBeforeTheNextTry(): void
    {
        $gateway = $this->gateway([self::answer([], 'schema_enforcement_failed')], daily: 0.00002);

        self::assertInstanceOf(CeilingReached::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Trie')), self::FORMAT)));
        self::assertCount(1, $this->sent);
    }

    /**
     * @return iterable<string, array{string, bool, list<array<string, mixed>>}>
     */
    public static function cutAnswers(): iterable
    {
        yield 'un JSON coupé par le plafond' => ['max_tokens', true, [['type' => 'text', 'text' => '{"titre": "Pa']]];
        yield 'un JSON coupé qui se lit quand même' => ['max_tokens', true, [['type' => 'text', 'text' => '{"titre": "Pa"}']]];
        yield 'un refus à la place du JSON' => ['refusal', true, [['type' => 'text', 'text' => 'Non.']]];
        yield 'un appel d\'outil coupé par la fenêtre' => ['model_context_window_exceeded', false, [['type' => 'tool_use', 'id' => 'c', 'name' => 'lire', 'input' => ['n' => 1]]]];
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    #[DataProvider('cutAnswers')]
    public function testACutAnswerIsNeverTakenForAWholeOneNorAskedAgain(string $reason, bool $formatted, array $content): void
    {
        $gateway = $this->gateway([self::answer($content, $reason)]);
        $failure = self::failureOf(static fn () => $gateway->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Trie')), $formatted ? self::FORMAT : []));

        self::assertInstanceOf(UnfinishedAnswer::class, $failure);
        self::assertSame($reason, $failure->stopReason);
        self::assertCount(1, $this->sent);
        self::assertSame(Outcome::Unreadable, $this->log->records()[0]->outcome);
    }

    public function testAPlainTextCutByTheCeilingIsStillReturned(): void
    {
        $result = $this->gateway([self::answer([['type' => 'text', 'text' => 'Il était une']], 'max_tokens')])->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Raconte')));

        self::assertSame('Il était une', self::textOf($result));
    }

    public function testAStreamThatDidNotHoldTheImposedFormBreaksAtItsEnd(): void
    {
        $gateway = $this->gateway([self::stream([
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => '{"titre": ']],
            ['type' => 'content_block_stop', 'index' => 0],
        ], 'schema_enforcement_failed')]);
        $stream = $gateway->stream(TestPurpose::Research, new MessageBag(Message::ofUser('Trie')), self::FORMAT);

        self::assertInstanceOf(UnfinishedAnswer::class, self::failureOf(static fn () => iterator_to_array($stream->getContent(), false)));
        self::assertSame(Outcome::Interrupted, $this->log->records()[0]->outcome);
    }

    public function testTheJsonIsReadInTheLastTextOfTheAnswerWithOrWithoutTheConversionOfSymfony(): void
    {
        $content = [['type' => 'thinking', 'thinking' => '', 'signature' => 's'], ['type' => 'text', 'text' => 'Je cherche.'], ['type' => 'text', 'text' => '{"titre": "Pain"}']];

        self::assertSame(['{"titre": "Pain"}'], self::texts($this->gateway([self::answer($content, 'end_turn')])->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Trie')), self::FORMAT)));

        $result = $this->gateway([self::answer($content, 'end_turn')], converted: true)->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Trie')), self::FORMAT);
        $objects = array_values(array_filter(self::parts($result), static fn (ResultInterface $part): bool => $part instanceof ObjectResult));

        self::assertSame(['titre' => 'Pain'], ($objects[0] ?? null)?->getContent());
        self::assertSame(Outcome::Answered, $this->log->records()[1]->outcome);
        self::assertSame(30, $this->log->records()[1]->costMicros);
    }

    public function testTheSchemaLeavesForClaudeInTheWordsOfJsonSchemaOnly(): void
    {
        $format = self::FORMAT;
        $format['response_format']['json_schema']['schema'] = [
            'type' => 'object',
            'x-order' => 1,
            'propertyOrdering' => ['nullable', 'genre'],
            'properties' => [
                'nullable' => ['type' => 'string', 'nullable' => true, 'example' => 'oui'],
                'genre' => ['type' => 'string', 'enum' => ['a', 'b'], 'nullable' => true],
                'liste' => ['type' => 'array', 'items' => ['type' => 'integer', 'nullable' => false, 'x-unit' => 'kg']],
            ],
            'required' => ['nullable', 'genre', 'liste'],
            'additionalProperties' => false,
        ];
        $this->gateway([self::text('{}')])->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Trie')), $format);

        self::assertSame([
            'type' => 'object',
            'properties' => [
                'nullable' => ['type' => ['string', 'null']],
                'genre' => ['anyOf' => [['type' => 'string', 'enum' => ['a', 'b']], ['type' => 'null']]],
                'liste' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
            'required' => ['nullable', 'genre', 'liste'],
            'additionalProperties' => false,
        ], $this->sent[0]['output_config']['format']['schema']);
    }

    public function testNothingLeavesThatAModelAlwaysThinkingRefuses(): void
    {
        $this->gateway([self::text('ok')])->ask(TestPurpose::Research, new MessageBag(Message::ofUser('Bonjour')), context: new CallContext(), capabilities: [Capability::WebSearch]);

        self::assertSame(['effort' => 'low'], $this->sent[0]['output_config']);
        self::assertSame([], array_intersect_key($this->sent[0], ['thinking' => 1, 'temperature' => 1, 'top_p' => 1, 'top_k' => 1]));
        self::assertNotContains($this->sent[0]['tool_choice']['type'] ?? 'auto', ['any', 'tool']);
    }

    /**
     * @param list<ResponseInterface> $responses
     */
    private function gateway(array $responses, string $model = 'claude-opus-5-6', bool $converted = false, ?float $daily = null): Gateway
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]];
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize([
            'currency' => 'USD',
            'zones' => ['default' => 'any'],
            'roles' => array_fill_keys(['light', 'standard', 'strong'], ['model' => 'main', 'fallbacks' => ['spare'], 'thinking' => 'minimal']),
            'models' => [
                'main' => ['model' => $model, 'platform' => 'anthropic', 'family' => 'claude', 'prices' => $price],
                'spare' => ['model' => 'claude-sonnet-5-6', 'platform' => 'anthropic', 'family' => 'claude', 'prices' => $price],
            ],
        ] + (null === $daily ? [] : ['ceilings' => ['daily' => $daily]]))));
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): ResponseInterface {
            $this->sent[] = json_decode((string) ($options['body'] ?? '{}'), true);

            return array_shift($responses) ?? throw new \LogicException('Un appel de trop.');
        });
        $events = null;

        if ($converted) {
            $events = new EventDispatcher();
            $events->addSubscriber(new PlatformSubscriber());
        }

        return new Gateway(
            $store,
            new ServiceLocator(['anthropic' => static fn (): PlatformInterface => AnthropicFactory::createPlatform('clé-test', $http, new ClaudeCatalog(), eventDispatcher: $events)]),
            new Ceilings($this->log, $this->clock),
            $this->log,
            $this->clock,
        );
    }

    private static function tool(string $name, string $description): Tool
    {
        return new Tool(new ExecutionReference(self::class, 'x'), $name, $description, ['type' => 'object', 'properties' => ['n' => ['type' => 'integer', 'description' => 'Son numéro.']], 'required' => ['n'], 'additionalProperties' => false]);
    }

    /**
     * @return list<string> les signatures des réflexions parties à cet appel
     */
    private function thoughts(int $call): array
    {
        $signatures = [];

        foreach ($this->sent[$call]['messages'] as $message) {
            foreach (\is_array($message['content']) ? $message['content'] : [] as $block) {
                if ('thinking' === $block['type']) {
                    $signatures[] = $block['signature'];
                }
            }
        }

        return $signatures;
    }

    private static function round(string $name): MockResponse
    {
        return self::answer([['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-'.$name], ['type' => 'tool_use', 'id' => 'call-'.$name, 'name' => 'lire', 'input' => ['n' => 1]]], 'tool_use');
    }

    private static function text(string $text): MockResponse
    {
        return self::answer([['type' => 'text', 'text' => $text]], 'end_turn');
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    private static function answer(array $content, string $reason): MockResponse
    {
        return new JsonMockResponse(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'content' => $content, 'stop_reason' => $reason, 'usage' => ['input_tokens' => 10, 'output_tokens' => 20]]);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private static function stream(array $blocks, string $reason): MockResponse
    {
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'm', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
            ...$blocks,
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $reason], 'usage' => ['output_tokens' => 20]],
            ['type' => 'message_stop'],
        ];

        return new MockResponse(array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events), ['response_headers' => ['content-type' => 'text/event-stream']]);
    }

    /**
     * @return list<ResultInterface>
     */
    private static function parts(ResultInterface $result): array
    {
        return $result instanceof \Symfony\AI\Platform\Result\MultiPartResult ? $result->getContent() : [$result];
    }

    /**
     * @return list<string>
     */
    private static function texts(ResultInterface $result): array
    {
        return array_map(static fn (TextResult $part): string => $part->getContent(), array_values(array_filter(self::parts($result), static fn (ResultInterface $part): bool => $part instanceof TextResult)));
    }

    private static function textOf(ResultInterface $result): string
    {
        return implode('', self::texts($result));
    }

    private static function failureOf(\Closure $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $failure) {
            return $failure;
        }

        return null;
    }
}
