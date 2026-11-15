<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\ActorRequired;
use ArnaudMoncondhuy\Synapse\ApprovalNotAllowed;
use ArnaudMoncondhuy\Synapse\ApprovalRequested;
use ArnaudMoncondhuy\Synapse\Briefing;
use ArnaudMoncondhuy\Synapse\Ceiling;
use ArnaudMoncondhuy\Synapse\DailyCeilingReached;
use ArnaudMoncondhuy\Synapse\Engine\AgentDefinition;
use ArnaudMoncondhuy\Synapse\Engine\Agents;
use ArnaudMoncondhuy\Synapse\Engine\ApprovalRule;
use ArnaudMoncondhuy\Synapse\Engine\ApprovalScope;
use ArnaudMoncondhuy\Synapse\Engine\DailyCeiling;
use ArnaudMoncondhuy\Synapse\Engine\Delegation;
use ArnaudMoncondhuy\Synapse\Engine\Memory;
use ArnaudMoncondhuy\Synapse\Engine\MemoryScope;
use ArnaudMoncondhuy\Synapse\Engine\NamedToolbox;
use ArnaudMoncondhuy\Synapse\Engine\Price;
use ArnaudMoncondhuy\Synapse\Engine\Skills;
use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use ArnaudMoncondhuy\Synapse\Engine\Transcript;
use ArnaudMoncondhuy\Synapse\Entry;
use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\Limit;
use ArnaudMoncondhuy\Synapse\NothingToResume;
use ArnaudMoncondhuy\Synapse\Progress;
use ArnaudMoncondhuy\Synapse\ProgressKind;
use ArnaudMoncondhuy\Synapse\Run;
use ArnaudMoncondhuy\Synapse\RunFinished;
use ArnaudMoncondhuy\Synapse\RunQueue;
use ArnaudMoncondhuy\Synapse\RunStatus;
use ArnaudMoncondhuy\Synapse\Testing\FixedGate;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryNoteStore;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryThreadStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Script;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Shelf;
use ArnaudMoncondhuy\Synapse\Thread;
use ArnaudMoncondhuy\Synapse\ThreadIsBusy;
use ArnaudMoncondhuy\Synapse\UnknownAgent;
use ArnaudMoncondhuy\Synapse\UnknownApproval;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * La boucle, éprouvée sur un faux modèle et un magasin en mémoire.
 */
final class SynapseTest extends TestCase
{
    private InMemoryThreadStore $store;

    private MockClock $clock;

    private Shelf $shelf;

    private string $instructions;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-15 10:00:00');
        $this->store = new InMemoryThreadStore($this->clock->now(...));
        $this->shelf = new Shelf();
        $this->instructions = sys_get_temp_dir().'/synapse-test-instructions.md';
        file_put_contents($this->instructions, 'Tu tiens une bibliothèque.');
    }

    protected function tearDown(): void
    {
        @unlink($this->instructions);
    }

    public function testAnAnswerWithoutToolCompletesTheRunInOneStep(): void
    {
        $script = new Script(Script::says('Bonjour.'));
        $synapse = $this->synapse($script);

        $heard = [];
        $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'))->id, static function (Progress $progress) use (&$heard): void {
            $heard[] = $progress->kind->value.':'.$progress->detail;
        });

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(1, $run->steps);
        self::assertSame(['text:Bonjour.'], $heard);
        self::assertSame([EntryKind::UserMessage, EntryKind::AssistantMessage], $this->kinds($run->threadId));
    }

    public function testAToolCallIsWrittenBeforeAndAfterItRuns(): void
    {
        $script = new Script(Script::calls('count_copies', ['title' => 'Germinal']), Script::says('Trois exemplaires.'));
        $synapse = $this->synapse($script);

        $run = $synapse->drive($synapse->start('librarian', 'Combien de Germinal ?', Actor::person('claire'))->id);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(2, $run->steps);
        self::assertSame(1, $this->shelf->counted);
        self::assertSame(
            [EntryKind::UserMessage, EntryKind::AssistantMessage, EntryKind::ToolStarted, EntryKind::ToolResult, EntryKind::AssistantMessage],
            $this->kinds($run->threadId),
        );

        $result = $this->store->entries($run->threadId)[3];
        self::assertFalse($result->payload['failed']);
        self::assertStringContainsString('"copies":3', $result->payload['message']['content']);
    }

    public function testAStepCeilingStopsTheRunAndContinueResumesWithoutRedoingAnything(): void
    {
        $script = new Script(
            Script::calls('lend_copy', ['title' => 'Germinal']),
            Script::calls('count_copies', ['title' => 'Germinal']),
            Script::says('C\'est fait.'),
        );
        $synapse = $this->synapse($script, new Ceiling(1_000_000, 2, 600));

        $first = $synapse->drive($synapse->start('librarian', 'Prête Germinal puis compte.', Actor::person('claire'))->id);

        self::assertSame(RunStatus::LimitReached, $first->status);
        self::assertSame(Limit::Steps, $first->limit);
        self::assertSame(1, $this->shelf->lent);
        self::assertSame(1, $this->shelf->counted);

        $second = $synapse->drive($synapse->resume($first->threadId)->id);

        self::assertSame(RunStatus::Completed, $second->status);
        self::assertSame(1, $second->steps);
        self::assertSame(3, $script->calls);
        self::assertSame(1, $this->shelf->lent, 'L\'écriture faite avant le plafond n\'est pas refaite.');
        self::assertSame(1, $this->shelf->counted);
    }

    public function testACostCeilingStopsTheRun(): void
    {
        $script = new Script(
            Script::calls('count_copies', ['title' => 'Germinal'], promptTokens: 1000, completionTokens: 100),
            Script::says('Jamais dit.'),
        );
        // 1000 × 1 + 100 × 5 = 1500 millionièmes de dollar, pour un plafond de 1000.
        $synapse = $this->synapse($script, new Ceiling(1000, 10, 600), new Price(1.0, 0.1, 5.0));

        $run = $synapse->drive($synapse->start('librarian', 'Combien ?', Actor::person('claire'))->id);

        self::assertSame(RunStatus::LimitReached, $run->status);
        self::assertSame(Limit::Cost, $run->limit);
        self::assertSame(1500, $run->costMicros);
        self::assertSame(1, $script->calls);
        self::assertSame(1, $this->shelf->counted, 'L\'outil demandé avant le plafond a reçu sa réponse.');
    }

    public function testADurationCeilingStopsTheRun(): void
    {
        $shelf = $this->shelf;
        $clock = $this->clock;
        $script = new Script(Script::calls('count_copies', ['title' => 'Germinal']), Script::says('Jamais dit.'));
        $synapse = $this->synapse($script, new Ceiling(1_000_000, 10, 60));

        $run = $synapse->start('librarian', 'Combien ?', Actor::person('claire'));
        $run = $synapse->drive($run->id, static function (Progress $progress) use ($clock): void {
            $clock->sleep(61);
        });

        self::assertSame(RunStatus::LimitReached, $run->status);
        self::assertSame(Limit::Duration, $run->limit);
        self::assertSame(1, $shelf->counted);
    }

    public function testAFailingToolIsExplainedToTheModelAndTheRunGoesOn(): void
    {
        $script = new Script(Script::calls('burn_shelf'), Script::says('L\'étagère a brûlé.'));
        $synapse = $this->synapse($script);

        $run = $synapse->drive($synapse->start('librarian', 'Brûle.', Actor::person('claire'))->id);

        self::assertSame(RunStatus::Completed, $run->status);
        $result = $this->store->entries($run->threadId)[3];
        self::assertTrue($result->payload['failed']);
        self::assertSame('L\'outil « burn_shelf » a refusé : L\'étagère a pris feu. Rien n\'a été fait.', $result->payload['message']['content']);
        self::assertStringContainsString(\DomainException::class, $result->payload['error']);
    }

    public function testAnUnknownToolAndBadArgumentsAreExplainedToTheModel(): void
    {
        $script = new Script(Script::calls('fly_away'), Script::calls('count_copies', []), Script::says('Tant pis.'));
        $synapse = $this->synapse($script);

        $run = $synapse->drive($synapse->start('librarian', 'Essaie.', Actor::person('claire'))->id);
        $entries = $this->store->entries($run->threadId);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertStringContainsString('Outils disponibles : count_copies, lend_copy, burn_shelf.', $entries[3]->payload['message']['content']);
        self::assertStringContainsString('n\'a pas pu lire ces arguments', $entries[6]->payload['message']['content']);
        self::assertStringContainsString('Paramètres attendus : {"title":', $entries[6]->payload['message']['content']);
        self::assertSame(0, $this->shelf->counted);
    }

    public function testAnInterruptedWriteIsNeverReplayed(): void
    {
        $run = $this->interruptedDuring('lend_copy');
        $synapse = $this->synapse(new Script(Script::says('Je vérifie d\'abord.')));

        $run = $synapse->drive($run->id);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(0, $this->shelf->lent);
        $result = $this->store->entries($run->threadId)[3];
        self::assertTrue($result->payload['interrupted']);
        self::assertStringContainsString('on ne sait pas s\'il a agi', $result->payload['message']['content']);
    }

    public function testAnInterruptedReadIsReplayed(): void
    {
        $run = $this->interruptedDuring('count_copies');
        $synapse = $this->synapse(new Script(Script::says('Trois.')));

        $run = $synapse->drive($run->id);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(1, $this->shelf->counted);
        self::assertSame(
            [EntryKind::UserMessage, EntryKind::AssistantMessage, EntryKind::ToolStarted, EntryKind::ToolResult, EntryKind::AssistantMessage],
            $this->kinds($run->threadId),
        );
    }

    public function testTheRunActsInTheNameOfItsActor(): void
    {
        $gate = new FixedGate();
        $synapse = $this->synapse(new Script(Script::says('Bonjour.')), gate: $gate);

        $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::service('return-desk'))->id);

        self::assertSame(['return-desk'], $gate->actors);
        self::assertTrue($run->actor->isService);
    }

    public function testARefusedToolIsNeitherShownNorRunAndTheModelIsToldWhy(): void
    {
        $gate = new FixedGate(['lend_copy' => 'ce compte ne prête pas de livres']);
        $script = new Script(Script::calls('lend_copy', ['title' => 'Germinal']), Script::says('Je ne peux pas prêter.'));
        $synapse = $this->synapse($script, gate: $gate);

        $run = $synapse->drive($synapse->start('librarian', 'Prête Germinal.', Actor::person('bruno'))->id);
        $entries = $this->store->entries($run->threadId);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(0, $this->shelf->lent);
        self::assertSame([EntryKind::UserMessage, EntryKind::AssistantMessage, EntryKind::ToolResult, EntryKind::AssistantMessage], $this->kinds($run->threadId));
        self::assertTrue($entries[2]->payload['refused']);
        self::assertSame('L\'outil « lend_copy » t\'est refusé : ce compte ne prête pas de livres. Rien n\'a été fait.', $entries[2]->payload['message']['content']);
        self::assertSame(['count_copies', 'burn_shelf'], $script->offeredTools[0]);
        self::assertStringContainsString('- lend_copy : ce compte ne prête pas de livres', $script->inputs[0]);
    }

    public function testAToolResultThatOverflowsIsCutAndSaysSo(): void
    {
        $script = new Script(Script::calls('count_copies', ['title' => str_repeat('Germinal ', 200)]), Script::says('Trop long.'));
        $synapse = $this->synapse($script, toolResultLimit: 1000);

        $run = $synapse->drive($synapse->start('librarian', 'Combien ?', Actor::person('claire'))->id);
        $content = $this->store->entries($run->threadId)[3]->payload['message']['content'];

        self::assertStringEndsWith('Précise ta demande pour en recevoir moins.]', $content);
        self::assertStringContainsString('[Résultat coupé : 1000 caractères rendus sur ', $content);
        self::assertLessThan(1200, mb_strlen($content));
    }

    public function testASilentCallIsAskedAgainAndTheRunGoesOn(): void
    {
        $script = new Script(Script::stalls(), Script::says('Bonjour.'));
        $synapse = $this->synapse($script);

        $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'))->id);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(1, $run->steps);
        self::assertSame(2, $script->calls);
    }

    public function testACallThatStaysSilentThreeTimesFailsTheRunWhichCanBeResumed(): void
    {
        $script = new Script(Script::stalls(), Script::stalls(), Script::stalls(), Script::says('Bonjour.'));
        $synapse = $this->synapse($script);

        $failed = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'))->id);

        self::assertSame(RunStatus::Failed, $failed->status);
        self::assertStringContainsString('Idle timeout reached.', (string) $failed->error);
        self::assertSame(EntryKind::Note, $this->store->entries($failed->threadId)[1]->kind);

        $resumed = $synapse->drive($synapse->resume($failed->threadId)->id);

        self::assertSame(RunStatus::Completed, $resumed->status);
    }

    public function testTheSameEventReceivedTwiceStartsOneRun(): void
    {
        $synapse = $this->synapse(new Script(Script::says('Rangé.')));

        $first = $synapse->start('librarian', 'Un livre est rendu.', Actor::service('return-desk'), key: 'return:42');
        $second = $synapse->start('librarian', 'Un livre est rendu.', Actor::service('return-desk'), key: 'return:42');
        $other = $synapse->start('librarian', 'Un livre est rendu.', Actor::service('return-desk'), key: 'return:43');

        self::assertSame($first->id, $second->id);
        self::assertNotSame($first->id, $other->id);
        self::assertCount(1, $this->store->entries($first->threadId));
    }

    public function testAnAgentWithAServiceAccountActsUnderItWhenNobodyIsNamed(): void
    {
        $withAccount = $this->synapse(new Script(), actsAs: Actor::service('return-desk'));

        self::assertSame('return-desk', $withAccount->start('librarian', 'Un livre est rendu.')->actor->identifier);

        $this->expectException(ActorRequired::class);
        $this->synapse(new Script())->start('librarian', 'Un livre est rendu.');
    }

    public function testADailyCeilingRefusesOneRunTooMany(): void
    {
        $synapse = $this->synapse(new Script(), dailyCeiling: new DailyCeiling(2, 1_000_000));
        $synapse->start('librarian', 'Un.', Actor::service('return-desk'));
        $synapse->start('librarian', 'Deux.', Actor::service('return-desk'));

        $this->clock->modify('+1 day');
        $synapse->start('librarian', 'Le lendemain.', Actor::service('return-desk'));

        $this->clock->modify('-1 day');
        $this->expectException(DailyCeilingReached::class);
        $synapse->start('librarian', 'Trois.', Actor::service('return-desk'));
    }

    public function testARunHeldByAnotherProgramIsLeftAloneUntilItsLeaseExpires(): void
    {
        $script = new Script(Script::says('Bonjour.'));
        $synapse = $this->synapse($script);
        $run = $synapse->start('librarian', 'Bonjour ?', Actor::person('claire'));
        $this->store->claim($run->id, 'another-program', $this->clock->now(), $this->clock->now()->modify('+300 seconds'));

        self::assertSame(RunStatus::Running, $synapse->drive($run->id)->status);
        self::assertSame(0, $script->calls);

        $this->clock->sleep(301);

        self::assertSame(RunStatus::Completed, $synapse->drive($run->id)->status);
        self::assertSame(1, $script->calls);
    }

    public function testAProgramThatLostItsLeaseStopsWithoutWritingAnything(): void
    {
        $script = new Script(Script::calls('count_copies', ['title' => 'Germinal']), Script::says('Jamais dit.'));
        $events = new EventDispatcher();
        $finished = 0;
        $events->addListener(RunFinished::class, static function () use (&$finished): void {
            ++$finished;
        });
        $synapse = $this->synapse($script, events: $events);
        $run = $synapse->start('librarian', 'Combien ?', Actor::person('claire'));

        $store = $this->store;
        $clock = $this->clock;
        $run = $synapse->drive($run->id, static function (Progress $progress) use ($store, $clock, $run): void {
            if (ProgressKind::ToolStarted === $progress->kind) {
                // Pendant que l'outil tourne, le bail échoit et un autre programme reprend le travail.
                $store->expireLease($run->id);
                $store->claim($run->id, 'another-program', $clock->now(), $clock->now()->modify('+300 seconds'));
            }
        });

        self::assertSame(RunStatus::Running, $run->status);
        self::assertSame(1, $script->calls);
        self::assertSame(0, $finished);
        self::assertSame([EntryKind::UserMessage, EntryKind::AssistantMessage, EntryKind::ToolStarted], $this->kinds($run->threadId));
    }

    public function testAbandonedRunsAreRecoveredOnTheSpotOrThroughTheQueue(): void
    {
        $run = $this->interruptedDuring('count_copies');

        $queue = new class implements RunQueue {
            /** @var list<string> */
            public array $pushed = [];

            public function push(string $runId): void
            {
                $this->pushed[] = $runId;
            }
        };
        self::assertSame(1, $this->synapse(new Script(), queue: $queue)->recover());
        self::assertSame([$run->id], $queue->pushed);

        self::assertSame(1, $this->synapse(new Script(Script::says('Trois.')))->recover());
        self::assertSame(RunStatus::Completed, $this->store->run($run->id)?->status);
        self::assertSame(0, $this->synapse(new Script())->recover());
    }

    public function testDeferringNeedsAQueue(): void
    {
        $this->expectException(\LogicException::class);
        $this->synapse(new Script())->defer('run-1');
    }

    public function testTheApplicationIsToldOnceWhenARunFinishes(): void
    {
        $events = new EventDispatcher();
        $heard = [];
        $events->addListener(RunFinished::class, static function (RunFinished $event) use (&$heard): void {
            $heard[] = $event->run->status;
        });
        $synapse = $this->synapse(new Script(Script::says('Bonjour.')), events: $events);

        $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'))->id);
        $synapse->drive($run->id);

        self::assertSame([RunStatus::Completed], $heard);
    }

    public function testARunTakenUpTooManyTimesIsAbandoned(): void
    {
        $synapse = $this->synapse(new Script());
        $run = $synapse->start('librarian', 'Bonjour ?', Actor::person('claire'));

        for ($i = 0; $i < 5; ++$i) {
            $this->store->claim($run->id, 'crashing-program', $this->clock->now(), $this->clock->now());
            $this->clock->sleep(1);
        }

        $run = $synapse->drive($run->id);

        self::assertSame(RunStatus::Failed, $run->status);
        self::assertStringContainsString('repris 5 fois sans aboutir', (string) $run->error);
    }

    public function testAGestureTheRuleKeepsForAPersonWaitsWithoutRunning(): void
    {
        $events = new EventDispatcher();
        $asked = [];
        $events->addListener(ApprovalRequested::class, static function (ApprovalRequested $event) use (&$asked): void {
            $asked[] = $event->approval->tool;
        });
        $script = new Script(Script::calls('lend_copy', ['title' => 'Germinal']));
        $synapse = $this->synapse($script, events: $events, approval: new ApprovalRule(ApprovalScope::Writes, 86400));

        $heard = [];
        $run = $synapse->drive($synapse->start('librarian', 'Prête Germinal.', Actor::person('claire'))->id, static function (Progress $progress) use (&$heard): void {
            $heard[] = $progress->kind->value.':'.$progress->detail;
        });
        $approval = $synapse->approvalOf($run->id);

        self::assertSame(RunStatus::AwaitingApproval, $run->status);
        self::assertFalse($run->status->isFinished());
        self::assertSame(0, $this->shelf->lent);
        self::assertSame([EntryKind::UserMessage, EntryKind::AssistantMessage, EntryKind::ApprovalRequested], $this->kinds($run->threadId));
        self::assertSame(['approval_requested:lend_copy'], $heard);
        self::assertSame(['lend_copy'], $asked);
        self::assertSame('lend_copy', $approval?->tool);
        self::assertSame(['title' => 'Germinal'], $approval->arguments);
        self::assertSame('Prêter un exemplaire de « Germinal ».', $approval->gesture);
        self::assertSame(3, $approval->request);
        self::assertEquals($this->clock->now()->modify('+1 day'), $approval->expiresAt);
        self::assertStringContainsString('Ces outils ne partent qu\'avec l\'accord d\'une personne : lend_copy, burn_shelf.', $script->inputs[0]);

        // Mené de nouveau, le travail ne bouge pas : ni appel au modèle, ni seconde demande.
        self::assertSame(RunStatus::AwaitingApproval, $synapse->drive($run->id)->status);
        self::assertCount(3, $this->store->entries($run->threadId));
        self::assertSame(0, $synapse->recover());

        $this->expectException(ThreadIsBusy::class);
        $synapse->start('librarian', 'Et Nana ?', Actor::person('claire'), $run->threadId);
    }

    public function testAGrantedGestureRunsOnceUnderThePersonWhoGrantsThenTheRunGoesOn(): void
    {
        $gate = new FixedGate();
        $script = new Script(Script::calls('lend_copy', ['title' => 'Germinal']), Script::says('C\'est prêté.'));
        $synapse = $this->synapse($script, gate: $gate, actsAs: Actor::service('return-desk'), approval: new ApprovalRule(ApprovalScope::Writes, 86400));
        $run = $synapse->drive($synapse->start('librarian', 'Un Germinal est demandé.')->id);
        $request = $synapse->approvalOf($run->id)->request ?? 0;

        $heard = [];
        $listener = static function (Progress $progress) use (&$heard): void {
            $heard[] = $progress->kind->value.':'.$progress->detail;
        };
        $run = $gate->during(Actor::person('claire'), static fn (): Run => $synapse->approve($run->id, $request, $listener));

        self::assertSame(RunStatus::Pending, $run->status);
        self::assertSame(1, $this->shelf->lent);
        self::assertSame(['tool_started:lend_copy', 'tool_finished:lend_copy'], $heard);
        self::assertNull($synapse->approvalOf($run->id));
        self::assertSame(
            [EntryKind::UserMessage, EntryKind::AssistantMessage, EntryKind::ApprovalRequested, EntryKind::ApprovalDecided, EntryKind::ToolStarted, EntryKind::ToolResult],
            $this->kinds($run->threadId),
        );
        $decision = $this->store->entries($run->threadId)[3]->payload;
        self::assertSame(['request' => $request, 'decision' => 'granted', 'by' => 'claire'], $decision);

        $run = $synapse->drive($run->id);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(1, $this->shelf->lent);
        self::assertSame(2, $run->steps);
        self::assertSame(['return-desk', 'claire', 'return-desk'], $gate->actors);

        $this->expectException(UnknownApproval::class);
        $gate->during(Actor::person('claire'), static fn (): Run => $synapse->approve($run->id, $request));
    }

    public function testARefusedGestureIsNotDoneAndTheModelIsToldWhy(): void
    {
        $gate = new FixedGate();
        $script = new Script(Script::calls('lend_copy', ['title' => 'Germinal']), Script::says('Entendu, je ne le prête pas.'));
        $synapse = $this->synapse($script, gate: $gate, approval: new ApprovalRule(ApprovalScope::Writes, 86400));
        $run = $synapse->drive($synapse->start('librarian', 'Prête Germinal.', Actor::person('claire'))->id);
        $request = $synapse->approvalOf($run->id)->request ?? 0;

        $run = $gate->during(Actor::person('claire'), static fn (): Run => $synapse->refuse($run->id, $request, 'ce livre est réservé'));
        $entries = $this->store->entries($run->threadId);

        self::assertSame(RunStatus::Pending, $run->status);
        self::assertSame(0, $this->shelf->lent);
        self::assertSame(['request' => $request, 'decision' => 'refused', 'by' => 'claire', 'reason' => 'ce livre est réservé'], $entries[3]->payload);
        self::assertSame(EntryKind::ToolResult, $entries[4]->kind);
        self::assertTrue($entries[4]->payload['refused']);
        self::assertStringContainsString('Une personne a refusé que l\'outil « lend_copy » soit appelé : ce livre est réservé. Rien n\'a été fait.', $entries[4]->payload['message']['content']);

        self::assertSame(RunStatus::Completed, $synapse->drive($run->id)->status);
        self::assertSame(0, $this->shelf->lent);
    }

    public function testADecisionIsMadeBySomeoneWhoHasTheRightAndOnTheRequestTheySaw(): void
    {
        $gate = new FixedGate(personal: ['bruno' => ['lend_copy' => 'ce compte ne prête pas de livres']]);
        $synapse = $this->synapse(new Script(Script::calls('lend_copy', ['title' => 'Germinal'])), gate: $gate, approval: new ApprovalRule(ApprovalScope::Writes, 86400));
        $run = $synapse->drive($synapse->start('librarian', 'Prête Germinal.', Actor::person('claire'))->id);
        $request = $synapse->approvalOf($run->id)->request ?? 0;

        $nobody = $this->failureOf(static fn (): Run => $synapse->approve($run->id, $request));
        $withoutRight = $this->failureOf(static fn (): Run => $gate->during(Actor::person('bruno'), static fn (): Run => $synapse->approve($run->id, $request)));
        $staleScreen = $this->failureOf(static fn (): Run => $gate->during(Actor::person('claire'), static fn (): Run => $synapse->approve($run->id, $request + 7)));
        $staleRefusal = $this->failureOf(static fn (): Run => $gate->during(Actor::person('claire'), static fn (): Run => $synapse->refuse($run->id, $request + 7)));

        self::assertInstanceOf(ApprovalNotAllowed::class, $nobody);
        self::assertInstanceOf(ApprovalNotAllowed::class, $withoutRight);
        self::assertStringContainsString('ce compte ne prête pas de livres', $withoutRight->getMessage());
        self::assertInstanceOf(UnknownApproval::class, $staleScreen);
        self::assertInstanceOf(UnknownApproval::class, $staleRefusal);

        // Rien n'a bougé : la demande attend toujours, intacte.
        self::assertSame(0, $this->shelf->lent);
        self::assertSame(RunStatus::AwaitingApproval, $this->store->run($run->id)?->status);
        self::assertSame($request, $synapse->approvalOf($run->id)?->request);
        self::assertCount(3, $this->store->entries($run->threadId));
    }

    public function testARequestNobodyAnswersCancelsTheRunAndLeavesTheThreadReadable(): void
    {
        $events = new EventDispatcher();
        $finished = [];
        $events->addListener(RunFinished::class, static function (RunFinished $event) use (&$finished): void {
            $finished[] = $event->run->status;
        });
        $script = new Script(Script::calls('lend_copy', ['title' => 'Germinal']), Script::says('Bonjour.'));
        $synapse = $this->synapse($script, events: $events, approval: new ApprovalRule(ApprovalScope::Writes, 3600));
        $run = $synapse->drive($synapse->start('librarian', 'Prête Germinal.', Actor::person('claire'))->id);

        $this->clock->sleep(3500);
        self::assertSame(0, $synapse->recover());

        $this->clock->sleep(200);
        self::assertSame(1, $synapse->recover());
        self::assertSame(0, $synapse->recover());

        $run = $this->store->run($run->id);
        $entries = $this->store->entries($run->threadId ?? '');

        self::assertSame(RunStatus::Cancelled, $run?->status);
        self::assertFalse($run->status->canBeResumed());
        self::assertSame(0, $this->shelf->lent);
        self::assertSame([RunStatus::Cancelled], $finished);
        self::assertSame('expired', $entries[3]->payload['decision']);
        self::assertTrue($entries[4]->payload['expired']);
        self::assertStringContainsString('Personne n\'a répondu à temps', $entries[4]->payload['message']['content']);

        // Le fil reste lisible : la conversation y reprend.
        $next = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'), $run->threadId)->id);
        self::assertSame(RunStatus::Completed, $next->status);
    }

    public function testOnlyWhatCannotBeUndoneWaitsUnderTheDestructiveRule(): void
    {
        $script = new Script(Script::calls('lend_copy', ['title' => 'Germinal']), Script::calls('burn_shelf'));
        $synapse = $this->synapse($script, approval: new ApprovalRule(ApprovalScope::Destructive, 3600));

        $run = $synapse->drive($synapse->start('librarian', 'Prête Germinal, puis brûle tout.', Actor::person('claire'))->id);

        self::assertSame(1, $this->shelf->lent);
        self::assertSame(RunStatus::AwaitingApproval, $run->status);
        self::assertSame('burn_shelf', $synapse->approvalOf($run->id)?->tool);
        self::assertNull($synapse->approvalOf($run->id)->gesture, 'Un outil qui ne sait pas dire son geste laisse la demande sans phrase.');
        self::assertSame('DomainException : Ce geste ne se dit pas.', $this->store->entries($run->threadId)[5]->payload['gesture_error']);
        self::assertStringContainsString('l\'accord d\'une personne : burn_shelf.', $script->inputs[0]);
    }

    public function testTheTimeSpentWaitingDoesNotCountInTheDurationOfTheRun(): void
    {
        $gate = new FixedGate();
        $script = new Script(Script::calls('lend_copy', ['title' => 'Germinal']), Script::says('C\'est prêté.'));
        $synapse = $this->synapse($script, new Ceiling(1_000_000, 20, 600), gate: $gate, approval: new ApprovalRule(ApprovalScope::Writes, 86400));
        $run = $synapse->drive($synapse->start('librarian', 'Prête Germinal.', Actor::person('claire'))->id);
        $request = $synapse->approvalOf($run->id)->request ?? 0;

        $this->clock->sleep(7200);
        $run = $gate->during(Actor::person('claire'), static fn (): Run => $synapse->approve($run->id, $request));
        $run = $synapse->drive($run->id);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(7200, $run->waitedSeconds);
        self::assertSame(0, $run->activeSeconds($this->clock->now()));
    }

    public function testAGrantedGestureCutShortIsNotReplayedAlone(): void
    {
        $gate = new FixedGate();
        $script = new Script(Script::calls('lend_copy', ['title' => 'Germinal']), Script::says('Je vérifie d\'abord.'));
        $synapse = $this->synapse($script, gate: $gate, approval: new ApprovalRule(ApprovalScope::Writes, 86400));
        $run = $synapse->drive($synapse->start('librarian', 'Prête Germinal.', Actor::person('claire'))->id);
        $request = $synapse->approvalOf($run->id)->request ?? 0;

        $crash = $this->failureOf(static fn (): Run => $gate->during(Actor::person('claire'), static fn (): Run => $synapse->approve($run->id, $request, static function (): never {
            throw new \RuntimeException('Le programme tombe.');
        })));
        self::assertSame('Le programme tombe.', $crash->getMessage());

        $this->store->expireLease($run->id);
        self::assertSame(1, $synapse->recover());
        $run = $this->store->run($run->id);

        self::assertSame(RunStatus::Completed, $run?->status);
        self::assertSame(1, $run->recoveries);
        self::assertSame(0, $this->shelf->lent);
        self::assertTrue($this->store->entries($run->threadId)[5]->payload['interrupted']);
    }

    public function testAThreadGrownTooLongIsSummarisedAndItsEndKeptWordForWord(): void
    {
        $script = new Script(
            Script::says('Bonjour Claire, je note que votre neveu aime Jules Verne.', promptTokens: 50),
            Script::calls('count_copies', ['title' => 'Germinal'], promptTokens: 1500),
            Script::says('Claire cherche un cadeau pour son neveu, qui aime Jules Verne.', promptTokens: 400, completionTokens: 100),
            Script::says('Trois exemplaires.', promptTokens: 300),
        );
        $synapse = $this->synapse($script, price: new Price(1.0, 1.0, 1.0), summarizeAbove: 1000);

        $first = $synapse->drive($synapse->start('librarian', 'Je cherche un cadeau pour mon neveu.', Actor::person('claire'))->id);
        $heard = [];
        $run = $synapse->drive($synapse->start('librarian', 'Combien de Germinal ?', Actor::person('claire'), $first->threadId)->id, static function (Progress $progress) use (&$heard): void {
            $heard[] = $progress->kind;
        });
        $entries = $this->store->entries($run->threadId);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(2, $run->steps, 'Un résumé n\'est pas un pas du travail.');
        self::assertSame(1500 + 500 + 300, $run->costMicros, 'Un résumé se paie.');
        self::assertContains(ProgressKind::Summarized, $heard);
        self::assertSame(
            [EntryKind::UserMessage, EntryKind::AssistantMessage, EntryKind::UserMessage, EntryKind::AssistantMessage, EntryKind::ToolStarted, EntryKind::ToolResult, EntryKind::Summary, EntryKind::AssistantMessage],
            $this->kinds($run->threadId),
        );
        self::assertSame(3, $entries[6]->payload['covers']);
        self::assertStringEndsWith('La demande en cours, mot pour mot : « Combien de Germinal ? »', $entries[6]->payload['text']);

        // Le modèle qui résume lit le récit du début, avec l'heure des demandes.
        self::assertStringContainsString('Demande [dimanche 15 novembre 2026, 10:00] : Je cherche un cadeau pour mon neveu.', $script->inputs[2]);
        self::assertStringContainsString('Agent : Bonjour Claire, je note que votre neveu aime Jules Verne.', $script->inputs[2]);
        self::assertStringNotContainsString('count_copies', $script->inputs[2], 'La fin du fil n\'est pas résumée.');

        // Le modèle qui poursuit lit le résumé, puis la fin du fil mot pour mot, et plus le début.
        self::assertStringContainsString('Voici le résumé du début de ce fil', $script->inputs[3]);
        self::assertStringContainsString('Claire cherche un cadeau pour son neveu, qui aime Jules Verne.', $script->inputs[3]);
        self::assertStringContainsString('count_copies', $script->inputs[3]);
        self::assertStringContainsString('copies', $script->inputs[3]);
        self::assertStringNotContainsString('Bonjour Claire', $script->inputs[3]);

        // Une demande suivante ne résume pas de nouveau : le fil relu est redevenu court.
        $again = new Script(Script::says('Avec plaisir.', promptTokens: 300));
        $next = $this->synapse($again, summarizeAbove: 1000);
        $next->drive($next->start('librarian', 'Merci.', Actor::person('claire'), $run->threadId)->id);

        self::assertStringContainsString('Voici le résumé du début de ce fil', $again->inputs[0]);
        self::assertStringContainsString('Trois exemplaires.', $again->inputs[0]);
        self::assertCount(1, array_filter($this->kinds($run->threadId), static fn (EntryKind $kind): bool => EntryKind::Summary === $kind));
    }

    public function testASummaryKeepsWholeExchangesWhenTheyFit(): void
    {
        $script = new Script(
            Script::says('Bonjour Claire, je note que votre neveu aime Jules Verne.', promptTokens: 50),
            Script::says('Nous avons trois exemplaires de Germinal.', promptTokens: 5000),
            Script::says('Claire cherche un cadeau pour son neveu, qui aime Jules Verne.', promptTokens: 400),
            Script::says('Avec plaisir.', promptTokens: 300),
        );
        $synapse = $this->synapse($script, summarizeAbove: 4000);

        $run = $synapse->drive($synapse->start('librarian', 'Je cherche un cadeau pour mon neveu.', Actor::person('claire'))->id);
        $synapse->drive($synapse->start('librarian', 'Combien de Germinal ?', Actor::person('claire'), $run->threadId)->id);
        $synapse->drive($synapse->start('librarian', 'Merci.', Actor::person('claire'), $run->threadId)->id);
        $summary = $this->store->entries($run->threadId)[5];

        // La coupe tombe entre deux échanges : le dernier échange fini et la demande en cours restent mot pour mot.
        self::assertSame(EntryKind::Summary, $summary->kind);
        self::assertSame(2, $summary->payload['covers']);
        self::assertStringNotContainsString('La demande en cours', $summary->payload['text']);
        self::assertStringNotContainsString('Germinal', $script->inputs[2]);
        self::assertStringContainsString('Nous avons trois exemplaires de Germinal.', $script->inputs[3]);
        self::assertStringContainsString('Merci.', $script->inputs[3]);
    }

    public function testASkillIsNamedInTheInstructionsAndReadOnlyWhenOpened(): void
    {
        $skill = sys_get_temp_dir().'/synapse-test-skill.md';
        file_put_contents($skill, "Un livre abîmé se met de côté.\nIl ne se prête plus.\n");
        $skills = new Skills(['damaged_book' => ['summary' => 'Que faire d\'un livre abîmé.', 'path' => $skill]]);
        $script = new Script(
            Script::calls(Skills::TOOL, ['name' => 'damaged_book']),
            Script::calls(Skills::TOOL, ['name' => 'lost_book']),
            Script::says('Je le mets de côté.'),
        );
        $synapse = $this->synapse($script, approval: new ApprovalRule(ApprovalScope::Writes, 3600), skills: $skills);

        try {
            $run = $synapse->drive($synapse->start('librarian', 'Ce Germinal est déchiré.', Actor::person('claire'))->id);
        } finally {
            unlink($skill);
        }

        $entries = $this->store->entries($run->threadId);

        self::assertSame(RunStatus::Completed, $run->status, 'Ouvrir une fiche ne demande l\'accord de personne.');
        self::assertContains(Skills::TOOL, $script->offeredTools[0]);
        self::assertStringContainsString('- damaged_book : Que faire d\'un livre abîmé.', $script->inputs[0]);
        self::assertStringNotContainsString('Il ne se prête plus.', $script->inputs[0], 'Le texte d\'une fiche n\'est lu qu\'à son ouverture.');
        self::assertSame("Un livre abîmé se met de côté.\nIl ne se prête plus.", $entries[3]->payload['message']['content']);
        self::assertTrue($entries[6]->payload['failed']);
        self::assertStringContainsString('Aucune fiche ne s\'appelle « lost_book ». Fiches disponibles : damaged_book.', $entries[6]->payload['message']['content']);
    }

    public function testAFactNotedInOneThreadIsRecalledInAnotherOfTheSameOwner(): void
    {
        $memory = new Memory(new InMemoryNoteStore(), MemoryScope::Owner, 'librarian');
        $rule = new ApprovalRule(ApprovalScope::Writes, 3600);

        $first = new Script(
            Script::calls(Memory::WRITE, ['name' => 'gouts-de-lecture', 'summary' => 'Elle préfère les romans courts.', 'text' => 'Moins de deux cents pages, et pas de poésie.']),
            Script::calls(Memory::WRITE, ['name' => 'Goûts !', 'summary' => 'x', 'text' => 'y']),
            Script::says('Entendu.'),
        );
        $synapse = $this->synapse($first, approval: $rule, memory: $memory);
        $run = $synapse->drive($synapse->start('librarian', 'Je préfère les romans courts.', Actor::person('claire'), owner: 'claire')->id);
        $entries = $this->store->entries($run->threadId);

        self::assertSame(RunStatus::Completed, $run->status, 'Écrire une note ne demande l\'accord de personne.');
        self::assertSame([], $entries[0]->payload['notes']);
        self::assertStringContainsString('Tu n\'as encore aucune note.', $first->inputs[0]);
        self::assertStringContainsString('Tu tiens des notes d\'un échange à l\'autre.', $first->inputs[0]);
        self::assertSame('La note « gouts-de-lecture » est écrite.', $entries[3]->payload['message']['content']);
        self::assertTrue($entries[6]->payload['failed']);
        self::assertStringContainsString('Le nom d\'une note s\'écrit en minuscules sans accent', $entries[6]->payload['message']['content']);

        // Un autre fil de la même personne : le sommaire lui est rappelé, et la note s'ouvre.
        $second = new Script(Script::calls(Memory::READ, ['name' => 'gouts-de-lecture']), Script::says('Voici un roman court.'));
        $synapse = $this->synapse($second, approval: $rule, memory: $memory);
        $run = $synapse->drive($synapse->start('librarian', 'Conseille-moi un livre.', Actor::person('claire'), owner: 'claire')->id);

        self::assertStringContainsString('Le sommaire de tes notes :\n- gouts-de-lecture : Elle préfère les romans courts.', $second->inputs[0]);
        self::assertStringNotContainsString('accord d\'une personne : lend_copy, burn_shelf, write_note', $second->inputs[0], 'Un outil du moteur n\'attend personne.');
        self::assertSame('Moins de deux cents pages, et pas de poésie.', $this->store->entries($run->threadId)[3]->payload['message']['content']);

        // Le fil d'une autre personne ne voit pas ces notes ; un fil sans propriétaire n'a pas de carnet.
        $other = new Script(Script::says('Bonjour.'));
        $this->synapse($other, memory: $memory)->drive($this->synapse($other, memory: $memory)->start('librarian', 'Bonjour ?', Actor::person('bruno'), owner: 'bruno')->id);
        $nobody = new Script(Script::says('Bonjour.'));
        $this->synapse($nobody, memory: $memory)->drive($this->synapse($nobody, memory: $memory)->start('librarian', 'Bonjour ?', Actor::person('bruno'))->id);

        self::assertStringContainsString('Tu n\'as encore aucune note.', $other->inputs[0]);
        self::assertContains(Memory::WRITE, $other->offeredTools[0]);
        self::assertStringNotContainsString('sommaire de tes notes', $nobody->inputs[0]);
        self::assertNotContains(Memory::WRITE, $nobody->offeredTools[0]);
    }

    public function testTheApplicationTellsTheAgentWhatItKnowsOfTheSubjectWithEachRequest(): void
    {
        $gate = new FixedGate();
        $briefing = new class($gate) implements Briefing {
            public function __construct(private readonly FixedGate $gate)
            {
            }

            public function about(Thread $thread, Actor $actor): string
            {
                return \sprintf('Fiche %s, lue au nom de %s : deux emprunts en cours.', $thread->subject ?? '?', $this->gate->actor()->identifier ?? 'personne');
            }
        };
        $script = new Script(Script::says('Elle a deux emprunts.'));
        $synapse = $this->synapse($script, gate: $gate, briefing: $briefing);

        $run = $synapse->drive($synapse->start('librarian', 'Où en est-elle ?', Actor::person('claire'), subject: 'member:7')->id);

        self::assertSame('Fiche member:7, lue au nom de claire : deux emprunts en cours.', $this->store->entries($run->threadId)[0]->payload['briefing']);
        self::assertStringContainsString('Ce que l\'application sait du sujet :\nFiche member:7, lue au nom de claire : deux emprunts en cours.\n\nLa demande :', $script->inputs[0]);
    }

    public function testATaskHandedToAnotherAgentRunsOnItsOwnThreadAndOnlyItsReportComesBack(): void
    {
        $parent = new Script(
            Script::calls(Delegation::TOOL, ['agent' => 'librarian', 'task' => 'Compte les exemplaires de Germinal.'], promptTokens: 1000),
            Script::says('Nous en avons trois.', promptTokens: 2000),
        );
        $child = new Script(
            Script::calls('count_copies', ['title' => 'Germinal'], promptTokens: 100),
            Script::says('Trois exemplaires de Germinal.', promptTokens: 200),
        );
        $synapse = $this->team($parent, $child);

        $run = $synapse->drive($synapse->start('coordinator', 'Combien de Germinal ?', Actor::person('claire'), subject: 'book:12', owner: 'claire')->id);
        $entries = $this->store->entries($run->threadId);
        $handed = $this->store->run($entries[3]->payload['child_run']);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame([EntryKind::UserMessage, EntryKind::AssistantMessage, EntryKind::ToolStarted, EntryKind::ToolResult, EntryKind::AssistantMessage], $this->kinds($run->threadId));
        self::assertSame('Trois exemplaires de Germinal.', $entries[3]->payload['message']['content']);
        self::assertSame(2, $run->steps);
        self::assertSame(1000 + 2000 + 100 + 200, $run->costMicros, 'Ce que le travail confié dépense compte dans le plafond de celui qui délègue.');

        // Le travail confié : un autre fil, le même acteur, et le lien vers celui qui l'a demandé.
        self::assertSame(RunStatus::Completed, $handed?->status);
        self::assertSame($run->id, $handed->parentId);
        self::assertSame('librarian', $handed->agent);
        self::assertSame('claire', $handed->actor->identifier);
        self::assertNotSame($run->threadId, $handed->threadId);
        self::assertSame($handed->threadId, $entries[3]->payload['child_thread']);
        self::assertSame('book:12', $this->store->thread($handed->threadId)?->subject);
        self::assertSame(1, $this->shelf->counted);

        // Celui qui délègue ne lit que le compte rendu ; celui qui reçoit ne délègue pas à son tour.
        self::assertStringContainsString('- librarian : Lit le catalogue.', $parent->inputs[0]);
        self::assertStringNotContainsString('copies', $parent->inputs[1]);
        self::assertStringContainsString('Compte les exemplaires de Germinal.', $child->inputs[0]);
        self::assertStringNotContainsString('Combien de Germinal ?', $child->inputs[0]);
        self::assertSame([Delegation::TOOL], $parent->offeredTools[0]);
        self::assertSame(['count_copies'], $child->offeredTools[0]);
    }

    public function testATaskHandedOverIsNotHandedTwiceWhenTheProgramDiesBeforeTheReportIsWritten(): void
    {
        $events = new EventDispatcher();
        $dies = true;
        $events->addListener(RunFinished::class, static function (RunFinished $event) use (&$dies): void {
            if ($dies && null !== $event->run->parentId) {
                $dies = false;

                throw new \RuntimeException('Le programme tombe.');
            }
        });
        $parent = new Script(Script::calls(Delegation::TOOL, ['agent' => 'librarian', 'task' => 'Compte les Germinal.']), Script::says('Trois.'));
        $child = new Script(Script::calls('count_copies', ['title' => 'Germinal']), Script::says('Trois exemplaires.'));
        $synapse = $this->team($parent, $child, $events);
        $run = $synapse->start('coordinator', 'Combien de Germinal ?', Actor::person('claire'));

        self::assertSame('Le programme tombe.', $this->failureOf(static fn (): Run => $synapse->drive($run->id))->getMessage());

        $this->store->expireLease($run->id);
        $run = $synapse->drive($run->id);

        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame(1, $this->shelf->counted, 'Le travail confié n\'a tourné qu\'une fois.');
        self::assertSame('Trois exemplaires.', $this->store->entries($run->threadId)[3]->payload['message']['content']);
    }

    public function testATaskCannotBeHandedToAnAgentOutsideTheList(): void
    {
        $parent = new Script(Script::calls(Delegation::TOOL, ['agent' => 'coordinator', 'task' => 'Fais-le toi-même.']), Script::says('Je ne peux pas.'));
        $synapse = $this->team($parent, new Script());

        $run = $synapse->drive($synapse->start('coordinator', 'Délègue.', Actor::person('claire'))->id);
        $result = $this->store->entries($run->threadId)[3]->payload;

        self::assertTrue($result['failed']);
        self::assertStringContainsString('Tu ne peux pas confier de tâche à « coordinator »', $result['message']['content']);
    }

    public function testEachRequestTellsTheModelWhenItWasMade(): void
    {
        $script = new Script(Script::says('Bonjour.'));
        $synapse = $this->synapse($script);

        $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'))->id);

        self::assertStringContainsString('[dimanche 15 novembre 2026, 10:00]', $script->inputs[0]);
        self::assertSame('Bonjour ?', $this->store->entries($run->threadId)[0]->payload['message']['content'], 'La ligne garde la demande telle qu\'elle a été posée.');
    }

    public function testARunWhoseAccountIsUnknownFails(): void
    {
        $synapse = $this->synapse(new Script(), gate: new FixedGate(unknown: ['ghost']));

        $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('ghost'))->id);

        self::assertSame(RunStatus::Failed, $run->status);
        self::assertStringContainsString('« ghost »', (string) $run->error);
    }

    public function testAFinishedRunIsNotDrivenAgain(): void
    {
        $script = new Script(Script::says('Bonjour.'));
        $synapse = $this->synapse($script);
        $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'))->id);

        self::assertSame($run->endedAt, $synapse->drive($run->id)->endedAt);
        self::assertSame(1, $script->calls);
    }

    public function testAConversationGoesOnInTheSameThread(): void
    {
        $script = new Script(Script::says('Bonjour.'), Script::says('Trois.'));
        $synapse = $this->synapse($script);

        $first = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'))->id);
        $second = $synapse->drive($synapse->start('librarian', 'Combien ?', Actor::person('claire'), $first->threadId)->id);

        self::assertSame($first->threadId, $second->threadId);
        self::assertCount(4, $this->store->entries($first->threadId));
    }

    public function testABusyThreadRefusesANewRun(): void
    {
        $synapse = $this->synapse(new Script());
        $run = $synapse->start('librarian', 'Bonjour ?', Actor::person('claire'));

        $this->expectException(ThreadIsBusy::class);
        $synapse->start('librarian', 'Encore ?', Actor::person('claire'), $run->threadId);
    }

    public function testAThreadEndedOnAnAnswerHasNothingToResume(): void
    {
        $synapse = $this->synapse(new Script(Script::says('Bonjour.')));
        $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'))->id);

        $this->expectException(NothingToResume::class);
        $synapse->resume($run->threadId);
    }

    public function testAnUnknownAgentIsRefused(): void
    {
        $this->expectException(UnknownAgent::class);
        $this->synapse(new Script())->start('nobody', 'Bonjour ?', Actor::person('claire'));
    }

    /**
     * Un fil laissé tel qu'un programme coupé en plein outil l'aurait laissé : le modèle a
     * demandé l'outil, l'outil est parti, et rien n'est revenu.
     */
    private function interruptedDuring(string $tool): Run
    {
        $transcript = new Transcript();
        $now = $this->clock->now();
        $thread = new Thread('thread-1', 'librarian', null, null, $now);
        $run = Run::pending('run-1', $thread->id, 'librarian', Actor::person('claire'), $now)->started($now)->afterModelCall(0);

        $this->store->openThread($thread);
        $this->store->createRun($run);
        $this->store->append($thread->id, $run->id, EntryKind::UserMessage, ['message' => $transcript->record(Message::ofUser('Occupe-toi de Germinal.'))]);
        $this->store->append($thread->id, $run->id, EntryKind::AssistantMessage, ['message' => $transcript->record(Message::ofAssistant(new ToolCall('', $tool, ['title' => 'Germinal'])))]);
        $this->store->append($thread->id, $run->id, EntryKind::ToolStarted, ['tool' => $tool, 'call' => '']);

        return $run;
    }

    private function synapse(
        Script $script,
        ?Ceiling $ceiling = null,
        ?Price $price = null,
        ?FixedGate $gate = null,
        int $toolResultLimit = 24000,
        ?RunQueue $queue = null,
        ?EventDispatcher $events = null,
        ?Actor $actsAs = null,
        ?DailyCeiling $dailyCeiling = null,
        ?ApprovalRule $approval = null,
        int $summarizeAbove = 100_000,
        ?Skills $skills = null,
        ?Memory $memory = null,
        ?Briefing $briefing = null,
    ): Synapse {
        $definition = new AgentDefinition(
            'librarian',
            $this->instructions,
            $script->platform(),
            'scripted',
            [],
            $price ?? new Price(0.0, 0.0, 0.0),
            $ceiling ?? new Ceiling(1_000_000, 20, 600),
            new NamedToolbox(new Toolbox([$this->shelf]), ['count_copies', 'lend_copy', 'burn_shelf']),
            $actsAs,
            $dailyCeiling,
            $approval ?? ApprovalRule::nothing(),
            $summarizeAbove,
            ['lend_copy' => $this->shelf, 'burn_shelf' => $this->shelf],
            $skills ?? new Skills(),
            $memory,
            $briefing,
        );

        return new Synapse(
            $this->store,
            new Agents(new ServiceLocator(['librarian' => static fn (): AgentDefinition => $definition])),
            $gate ?? new FixedGate(),
            $this->clock,
            $toolResultLimit,
            300,
            $queue,
            $events,
        );
    }

    /**
     * Un moteur à deux agents : un coordinateur sans outil, qui délègue à un bibliothécaire.
     */
    private function team(Script $coordinator, Script $librarian, ?EventDispatcher $events = null): Synapse
    {
        $price = new Price(1.0, 1.0, 1.0);
        $ceiling = new Ceiling(1_000_000, 20, 600);
        $both = new Delegation(['librarian' => 'Lit le catalogue.']);

        $agents = [
            'coordinator' => new AgentDefinition('coordinator', $this->instructions, $coordinator->platform(), 'scripted', [], $price, $ceiling, new NamedToolbox(new Toolbox([$this->shelf]), []), delegation: $both),
            'librarian' => new AgentDefinition('librarian', $this->instructions, $librarian->platform(), 'scripted', [], $price, $ceiling, new NamedToolbox(new Toolbox([$this->shelf]), ['count_copies']), delegation: new Delegation(['coordinator' => 'Coordonne.'])),
        ];

        return new Synapse(
            $this->store,
            new Agents(new ServiceLocator(array_map(static fn (AgentDefinition $agent): \Closure => static fn (): AgentDefinition => $agent, $agents))),
            new FixedGate(),
            $this->clock,
            24000,
            300,
            null,
            $events,
        );
    }

    /**
     * @param \Closure(): mixed $work
     */
    private function failureOf(\Closure $work): \Throwable
    {
        try {
            $work();
        } catch (\Throwable $failure) {
            return $failure;
        }

        self::fail('Une erreur était attendue.');
    }

    /**
     * @return list<EntryKind>
     */
    private function kinds(string $threadId): array
    {
        return array_map(static fn (Entry $entry): EntryKind => $entry->kind, $this->store->entries($threadId));
    }
}
