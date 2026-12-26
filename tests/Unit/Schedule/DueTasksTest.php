<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Schedule;

use ArnaudMoncondhuy\Synapse\ActsForAccount;
use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\Schedule\DueTasks;
use ArnaudMoncondhuy\Synapse\Schedule\TaskBook;
use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\TaskRunner;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryConversations;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryInitiatives;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryScheduledTasks;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryTaskPasses;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tool\ScheduleTaskTool;
use ArnaudMoncondhuy\Synapse\Trigger;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Ce qui est dû : une tâche posée par l'assistant passe une fois par heure prévue, au nom de sa
 * personne et en lecture seule, et ce qu'elle dit arrive dans sa conversation ; une tâche déclarée
 * avec son exécutant passe une fois par créneau de son horloge.
 */
final class DueTasksTest extends TestCase
{
    private MockClock $clock;

    private MockModelClient $client;

    private InMemoryScheduledTasks $tasks;

    private InMemoryTaskPasses $passes;

    private InMemoryConversations $conversations;

    private InMemoryInitiatives $journal;

    private Chat $chat;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-20 09:00:00', 'UTC');
        $this->tasks = new InMemoryScheduledTasks();
        $this->passes = new InMemoryTaskPasses();
        $this->conversations = new InMemoryConversations();
        $this->journal = new InMemoryInitiatives();
    }

    public function testAOneOffTaskPassesOnlyOnceEvenWhenTheCommandRunsTwice(): void
    {
        $due = $this->due(static fn (): ResultInterface => new TextResult('Le colis est arrivé.'));
        $this->tasks->add(self::task('t1', null));

        $first = $due->run();
        $second = $due->run();

        self::assertCount(1, $first);
        self::assertSame([], $second, 'une tâche faite ne repart pas');
        self::assertSame(ScheduledTaskState::Done, $this->tasks->find('t1')?->state);
        self::assertCount(1, $this->client->getCalls());
        self::assertCount(1, $this->journal->of('anne'));
    }

    public function testATaskPosedByTheAssistantPassesInTheContextOfItsAccount(): void
    {
        $acting = new class implements ActsForAccount {
            /** @var list<string> */
            public array $accounts = [];

            public ?string $during = null;

            public function run(string $account, callable $work): mixed
            {
                $this->accounts[] = $account;
                $this->during = $account;

                try {
                    return $work();
                } finally {
                    $this->during = null;
                }
            }
        };
        $seen = [];
        $due = $this->due(static function () use ($acting, &$seen): ResultInterface {
            $seen[] = $acting->during;

            return new TextResult('Le colis est arrivé.');
        }, acting: $acting);
        $this->tasks->add(self::task('t1', null));

        $due->run();

        self::assertSame(['anne'], $acting->accounts);
        self::assertSame(['anne'], $seen, 'la réponse se fait dans le contexte de son compte');
    }

    public function testARepeatedTaskMovesToItsNextTimeAndSkipsTheMissedOnes(): void
    {
        $due = $this->due(static fn (): ResultInterface => new TextResult('[rien] rien de neuf'));
        $this->tasks->add(self::task('t1', 'PT6H', new \DateTimeImmutable('2026-12-19 21:00:00')));

        $passes = $due->run();

        self::assertSame(InitiativeOutcome::Silent->label(), $passes[0]['outcome']);
        self::assertSame('rien de neuf', $passes[0]['reason']);
        $task = $this->tasks->find('t1');
        self::assertSame(ScheduledTaskState::Active, $task?->state);
        self::assertSame('2026-12-20 15:00', $task->nextAt?->format('Y-m-d H:i'), 'les passages manqués ne se rattrapent pas un à un');
        self::assertSame([], $due->run());
    }

    public function testWhatATaskSaysArrivesInItsConversationAndOtherwiseInANewOne(): void
    {
        $due = $this->due(static fn (): ResultInterface => new TextResult('Le colis est arrivé.'));
        $thread = $this->chat->open(TestPurpose::Chat, 'anne');
        $this->tasks->add(self::task('t1', null, conversation: $thread->id));

        $due->run();

        $messages = $this->conversations->messages($thread->id);
        self::assertStringContainsString('Le colis est arrivé.', end($messages) instanceof ConversationMessage ? (string) json_encode(end($messages)->content, \JSON_UNESCAPED_UNICODE) : '');

        $paused = $this->chat->open(TestPurpose::Chat, 'anne');
        $this->conversations->update($paused->paused(['tool' => 'x']));
        $this->tasks->add(self::task('t2', null, conversation: $paused->id));
        $due->run();

        self::assertSame([], $this->conversations->messages($paused->id), 'un fil qui attend un accord ne reçoit rien');
        $titles = array_map(static fn ($conversation): string => $conversation->title, $this->conversations->latest('anne'));
        self::assertContains('Programmé : Le colis', $titles);
        self::assertStringContainsString('**Programmé : Le colis**', (string) json_encode(array_map(static fn (ConversationMessage $message): array => $message->content, $this->conversations->messages($thread->id)), \JSON_UNESCAPED_UNICODE));
    }

    public function testATaskNeverWritesInTheConversationOfAnotherPerson(): void
    {
        $due = $this->due(static fn (): ResultInterface => new TextResult('Le colis est arrivé.'));
        $theirs = $this->chat->open(TestPurpose::Chat, 'paul');
        $this->tasks->add(self::task('t1', null, conversation: $theirs->id));

        $due->run();

        self::assertSame([], $this->conversations->messages($theirs->id));
    }

    public function testAPassingTaskCanOnlyReadAndNeverSeesTheToolThatPostsATask(): void
    {
        $due = $this->due(static fn (): ResultInterface => new TextResult('[rien]'), withTool: true);
        $this->tasks->add(self::task('t1', null));

        $due->run();

        $call = (string) json_encode($this->client->getCalls()[0], \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString(ScheduleTaskTool::NAME, $call, 'une tâche ne pose pas d\'autres tâches');
        self::assertStringContainsString(DueTasks::RULE, $call);
    }

    public function testAStoppedTaskNoLongerPasses(): void
    {
        $due = $this->due(static fn (): ResultInterface => new TextResult('Jamais dit.'));
        $this->tasks->add(self::task('t1', 'P1D'));
        $this->tasks->stop('t1', 'anne', $this->clock->now(), 'anne');

        self::assertSame([], $due->run());
        self::assertSame([], $this->client->getCalls());
    }

    public function testADeclaredTaskWithARunnerPassesOncePerSlotAndNeverForAnOldSlot(): void
    {
        $runner = new class implements TaskRunner {
            /** @var list<string> */
            public array $slots = [];

            public function task(): string
            {
                return 'sorting';
            }

            public function run(\DateTimeImmutable $slot): void
            {
                $this->slots[] = $slot->format('H:i');
            }
        };
        $list = new class implements TaskList {
            public function tasks(): iterable
            {
                yield new Task(TestPurpose::Sorting, [Trigger::cron('*/5 * * * *')]);
            }
        };

        $this->clock = new MockClock('2026-12-20 09:03:00', 'UTC');
        $due = $this->due(static fn (): ResultInterface => new TextResult('[rien]'), book: new TaskBook([$list], [$runner], [], TestPurpose::class));
        self::assertSame([], $due->run(), 'un créneau vieux de trois minutes ne part pas au premier passage');

        $this->clock->modify('+2 minutes');
        self::assertCount(1, $due->run());
        self::assertSame([], $due->run(), 'le même créneau ne repart pas');
        $this->clock->modify('+20 minutes');
        self::assertCount(1, $due->run(), 'les créneaux manqués se font en un seul passage');
        self::assertSame(['09:05', '09:25'], $runner->slots);
    }

    /**
     * @param \Closure(): ResultInterface $script
     */
    private function due(\Closure $script, bool $withTool = false, ?TaskBook $book = null, ?ActsForAccount $acting = null): DueTasks
    {
        $this->client = new MockModelClient($script);
        $platform = new Platform([new Provider('mock', [$this->client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $settings = new InMemorySettingsStore();
        $settings->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
        ])));
        $log = new InMemoryCallLog();
        $scope = new RunScope();
        $gateway = new Gateway($settings, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $this->clock), $log, $this->clock);
        $zone = new \DateTimeZone('Europe/Paris');
        $tools = $withTool ? [new ScheduleTaskTool($this->tasks, $scope, $this->clock, $zone)] : [];
        $assistant = new Assistant($gateway, new Toolbox($tools), new PermissionToolAccess(), $settings, $log, $scope);
        $this->chat = new Chat($assistant, $this->conversations, $this->clock, TestPurpose::class);

        return new DueTasks($this->tasks, $this->passes, $book ?? new TaskBook([], [], [], TestPurpose::class), $assistant, $this->chat, $this->conversations, $this->journal, $this->clock, new Timing($zone), TestPurpose::class, acting: $acting);
    }

    private static function task(string $id, ?string $every, ?\DateTimeImmutable $next = null, ?string $conversation = null): ScheduledTask
    {
        return new ScheduledTask($id, 'anne', $conversation, null, 'chat', 'Le colis', 'Regarder si le colis est arrivé et le dire.', $every, $next ?? new \DateTimeImmutable('2026-12-20 08:59:00'), ScheduledTaskState::Active, new \DateTimeImmutable('2026-12-19 18:00:00'));
    }
}
