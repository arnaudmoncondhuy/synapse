<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\ActorRequired;
use ArnaudMoncondhuy\Synapse\Ceiling;
use ArnaudMoncondhuy\Synapse\DailyCeilingReached;
use ArnaudMoncondhuy\Synapse\Engine\AgentDefinition;
use ArnaudMoncondhuy\Synapse\Engine\Agents;
use ArnaudMoncondhuy\Synapse\Engine\DailyCeiling;
use ArnaudMoncondhuy\Synapse\Engine\NamedToolbox;
use ArnaudMoncondhuy\Synapse\Engine\Price;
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
use ArnaudMoncondhuy\Synapse\Testing\InMemoryThreadStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Script;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Shelf;
use ArnaudMoncondhuy\Synapse\Thread;
use ArnaudMoncondhuy\Synapse\ThreadIsBusy;
use ArnaudMoncondhuy\Synapse\UnknownAgent;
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
     * @return list<EntryKind>
     */
    private function kinds(string $threadId): array
    {
        return array_map(static fn (Entry $entry): EntryKind => $entry->kind, $this->store->entries($threadId));
    }
}
