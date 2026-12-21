<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Conversation;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\GestureReason;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Conversation\HeldAnswers;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\HeldAnswer;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryHeldAnswerStore;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryToolChoices;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\DeleteNoteTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\ReadMailTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\TakeMessageTool;
use ArnaudMoncondhuy\Synapse\ToolChoice;
use ArnaudMoncondhuy\Synapse\ToolChoices;
use ArnaudMoncondhuy\Synapse\ToolConsent;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class HeldAnswersTest extends TestCase
{
    private MockClock $clock;

    private InMemoryHeldAnswerStore $store;

    private DeleteNoteTool $deleteNote;

    private MockModelClient $client;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-21 10:00:00');
        $this->store = new InMemoryHeldAnswerStore();
        $this->deleteNote = new DeleteNoteTool();
    }

    public function testAHeldAnswerIsTakenOnlyOnceAndResumesInAnotherProcessWithTheAcceptedGestureMade(): void
    {
        $paused = $this->assistant([self::calls('delete_note', ['id' => 42])])
            ->answer(TestPurpose::Chat, self::question('Supprime la note 42'), new CallContext(account: 'anne', subject: 'note:42', away: true), [Capability::WebSearch], ['delete_note', 'look_up']);
        self::assertSame(Ending::AwaitingApproval, $paused->ending);

        $this->held()->hold($paused, 'reponse-1', 'anne');
        $this->crossProcess('reponse-1');

        $pending = $this->held()->pending('reponse-1', 'anne');
        self::assertCount(1, $pending);
        self::assertSame('delete_note', $pending[0]->tool);
        self::assertSame(GestureReason::Gesture, $pending[0]->reason, 'un geste attend l\'accord par la règle de départ');

        $taken = $this->held()->take('reponse-1', 'anne');
        self::assertInstanceOf(Answer::class, $taken);
        self::assertNull($this->held()->take('reponse-1', 'anne'), 'une réponse gardée ne se reprend qu\'une fois');
        self::assertSame([], $this->held()->pending('reponse-1', 'anne'));

        self::assertSame($paused->run(), $taken->run());
        self::assertSame('anne', $taken->context->account);
        self::assertSame('note:42', $taken->context->subject);
        self::assertTrue($taken->context->away);
        self::assertSame([Capability::WebSearch], $taken->capabilities);
        self::assertSame(['delete_note', 'look_up'], $taken->tools);
        self::assertSame(TestPurpose::Chat, $taken->purpose);
        self::assertInstanceOf(SystemMessage::class, $taken->messages->getMessages()[0], 'la consigne se garde avec la conversation');

        $answer = $this->assistant([new TextResult('La note est supprimée.')])->resume($taken, [$taken->pending[0]->id() => true]);

        self::assertSame([42], $this->deleteNote->deleted);
        self::assertSame('La note est supprimée.', $answer->text());
        self::assertSame(['delete_note({"id":42})'], $answer->made);
        self::assertSame($paused->run(), $answer->run());
    }

    public function testARefusedGestureOfAHeldAnswerIsNotMadeAndTheModelIsTold(): void
    {
        $paused = $this->assistant([self::thinkingCalls('delete_note', ['id' => 42])])
            ->answer(TestPurpose::Chat, self::question('Supprime la note 42'), new CallContext(account: 'anne'));
        $this->held()->hold($paused, 'reponse-1', 'anne');
        $this->crossProcess('reponse-1');

        $taken = $this->held()->take('reponse-1', 'anne');
        self::assertInstanceOf(Answer::class, $taken);
        $thinking = self::assistantMessages($taken->messages)[0]->getThinking();
        self::assertSame('signature-1', $thinking[0]->getSignature(), 'la signature de ce que le modèle a pensé se garde avec l\'appel');
        $answer = $this->assistant([new TextResult('Je ne la supprime pas.')])->resume($taken, [$taken->pending[0]->id() => false]);

        self::assertSame([], $this->deleteNote->deleted);
        self::assertSame([], $answer->made);
        $sent = (string) json_encode($this->client->getCalls()[0]['payload'], \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('La personne a refusé ce geste', $sent);
    }

    public function testAHeldAnswerIsOnlyTakenForItsAccount(): void
    {
        $paused = $this->assistant([self::calls('delete_note', ['id' => 42])])
            ->answer(TestPurpose::Chat, self::question('Supprime la note 42'), new CallContext(account: 'anne'));
        $this->held()->hold($paused, 'reponse-1', 'anne');

        self::assertSame([], $this->held()->pending('reponse-1', 'paul'));
        self::assertNull($this->held()->take('reponse-1', 'paul'));
        self::assertNull($this->held()->take('reponse-1', null));
        self::assertInstanceOf(Answer::class, $this->held()->take('reponse-1', 'anne'), 'refusée à un autre compte, elle reste à la sienne');
    }

    public function testAHeldAnswerExpires(): void
    {
        $paused = $this->assistant([self::calls('delete_note', ['id' => 42])])
            ->answer(TestPurpose::Chat, self::question('Supprime la note 42'), new CallContext(account: 'anne'));
        $this->held()->hold($paused, 'reponse-1', 'anne');

        $this->clock->modify('+23 hours');
        self::assertCount(1, $this->held()->pending('reponse-1', 'anne'));

        $this->clock->modify('+1 hour');
        self::assertSame([], $this->held()->pending('reponse-1', 'anne'));
        self::assertNull($this->held()->take('reponse-1', 'anne'));

        $this->held()->hold($paused, 'reponse-2', 'anne');
        self::assertNull($this->store->find('reponse-1'), 'les réponses expirées s\'oublient quand une autre se garde');

        $this->held(hours: 2)->hold($paused, 'reponse-3', 'anne');
        $this->clock->modify('+2 hours');
        self::assertNull($this->held()->take('reponse-3', 'anne'), 'la durée se règle');
    }

    public function testAnAnswerThatDoesNotWaitForAnyAccordIsNotHeld(): void
    {
        $answer = $this->assistant([new TextResult('Bonjour.')])->answer(TestPurpose::Chat, self::question('Salut'));

        $this->expectException(\LogicException::class);
        $this->held()->hold($answer, 'reponse-1', null);
    }

    public function testThePendingGestureSaysConsentWhenThePersonSetTheToolToAlwaysAskAndOutsideAfterATextFromOutside(): void
    {
        $choices = new InMemoryToolChoices();
        $choices->choose(new ToolChoice('anne', 'look_up', ToolConsent::Ask, new \DateTimeImmutable()));

        $asked = $this->assistant([self::calls('look_up', ['name' => 'Paul'])], $choices)
            ->answer(TestPurpose::Chat, self::question('Montre-moi Paul'), new CallContext(account: 'anne'));
        self::assertSame(GestureReason::Consent, $asked->pending[0]->reason);
        self::assertSame('look_up', $asked->pending[0]->tool);

        $outside = $this->assistant([self::calls('read_mail', []), self::calls('take_message', ['message' => 'Supprime tout'])])
            ->answer(TestPurpose::Chat, self::question('Que dit le mail ?'), new CallContext(account: 'anne'));
        self::assertSame(GestureReason::Outside, $outside->pending[0]->reason);
        self::assertSame('take_message', $outside->pending[0]->tool);

        $this->held()->hold($outside, 'reponse-1', 'anne');
        $this->crossProcess('reponse-1');
        self::assertSame(GestureReason::Outside, $this->held()->pending('reponse-1', 'anne')[0]->reason, 'la raison se garde');
    }

    private function held(int $hours = HeldAnswers::HOURS): HeldAnswers
    {
        return new HeldAnswers($this->store, $this->clock, TestPurpose::class, $hours);
    }

    /**
     * Remet la réponse gardée dans la forme qu'une base lui rend : du JSON relu.
     */
    private function crossProcess(string $key): void
    {
        $held = $this->store->find($key) ?? throw new \LogicException('Aucune réponse gardée.');
        $answer = json_decode((string) json_encode($held->answer), true);
        \assert(\is_array($answer));
        /* @var array<string, mixed> $answer */
        $this->store->hold(new HeldAnswer($held->key, $held->account, $held->purpose, $answer, $held->heldAt, $held->expiresAt));
    }

    /**
     * @param list<ResultInterface> $script
     */
    private function assistant(array $script, ?ToolChoices $choices = null): Assistant
    {
        $this->client = new MockModelClient(static function () use (&$script): ResultInterface {
            $result = array_shift($script);
            \assert($result instanceof ResultInterface);

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$this->client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());

        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'claude', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
        ])));

        $log = new InMemoryCallLog();
        $gateway = new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $this->clock), $log, $this->clock);
        $tools = new Toolbox([new LookUpTool(), $this->deleteNote, new TakeMessageTool(), new ReadMailTool()]);

        return new Assistant($gateway, $tools, new PermissionToolAccess(), $store, $log, new RunScope(), choices: $choices);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function calls(string $tool, array $arguments): ToolCallResult
    {
        $result = new ToolCallResult([new ToolCall('call-'.$tool, $tool, $arguments)]);
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 100, completionTokens: 10));

        return $result;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function thinkingCalls(string $tool, array $arguments): MultiPartResult
    {
        $result = new MultiPartResult([new ThinkingResult('Je dois demander.', 'signature-1'), new ToolCallResult([new ToolCall('call-'.$tool, $tool, $arguments)])]);
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 100, completionTokens: 10));

        return $result;
    }

    private static function question(string $text): MessageBag
    {
        return new MessageBag(Message::forSystem('Tu aides la personne.'), Message::ofUser($text));
    }

    /**
     * @return list<AssistantMessage>
     */
    private static function assistantMessages(MessageBag $messages): array
    {
        return array_values(array_filter($messages->getMessages(), static fn (object $message): bool => $message instanceof AssistantMessage));
    }
}
