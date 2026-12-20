<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Schedule;

use ArnaudMoncondhuy\Synapse\Schedule\TaskBook;
use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\TaskRunner;
use ArnaudMoncondhuy\Synapse\TaskSample;
use ArnaudMoncondhuy\Synapse\TaskShowcase;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\DrawingPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Trigger;
use PHPUnit\Framework\TestCase;

/**
 * Le livre des tâches déclarées : ce que l'application en dit, et ce qui cloche dans ses
 * déclarations.
 */
final class TaskBookTest extends TestCase
{
    public function testATaskDeclaredTwiceCountsOnceAndTheFaultIsSaid(): void
    {
        $book = new TaskBook([self::list(new Task(TestPurpose::Sorting, [Trigger::cron('5 0 * * *', 'app:notes:lire')]), new Task(TestPurpose::Sorting))], [], [], TestPurpose::class);

        self::assertCount(1, $book->all());
        self::assertSame('5 0 * * *', $book->find('sorting')?->triggers[0]->cron, 'la première déclaration compte');
        self::assertSame(['La tâche « sorting » est déclarée deux fois : la seconde ne compte pas.'], $book->faults());
    }

    public function testATaskOfAnotherPurposeEnumAndARunnerWithoutClockAreFaults(): void
    {
        $runner = new class implements TaskRunner {
            public function task(): string
            {
                return 'chat';
            }

            public function run(\DateTimeImmutable $slot): void
            {
            }
        };
        $ghost = new class implements TaskRunner {
            public function task(): string
            {
                return 'inconnue';
            }

            public function run(\DateTimeImmutable $slot): void
            {
            }
        };
        $book = new TaskBook([self::list(new Task(TestPurpose::Chat, [Trigger::event('App\\Message\\Said', 'quand la personne écrit')]), new Task(DrawingPurpose::Drawing, name: 'dessin'))], [$runner, $ghost], [], TestPurpose::class);

        self::assertEqualsCanonicalizing([
            'La tâche « dessin » nomme un usage que '.TestPurpose::class.' ne déclare pas.',
            'La tâche « chat » a un exécutant mais aucune horloge : rien ne la ferait passer.',
            'Un exécutant fait passer « inconnue », qu\'aucune tâche ne déclare.',
        ], $book->faults());
        self::assertSame($runner, $book->runnerOf('chat'));
    }

    public function testWhatATaskSendsComesFromTheFirstShowcaseThatKnowsIt(): void
    {
        $silent = new class implements TaskShowcase {
            public function show(Task $task): ?TaskSample
            {
                return null;
            }
        };
        $talking = new class implements TaskShowcase {
            public function show(Task $task): TaskSample
            {
                return new TaskSample(sends: 'les notes du jour', instructions: 'Range ces notes.');
            }
        };
        $task = new Task(TestPurpose::Sorting);
        $book = new TaskBook([self::list($task)], [], [$silent, $talking], TestPurpose::class);

        self::assertSame('Range ces notes.', $book->sampleOf($task)?->instructions);
    }

    private static function list(Task ...$tasks): TaskList
    {
        return new class(array_values($tasks)) implements TaskList {
            /**
             * @param list<Task> $tasks
             */
            public function __construct(private array $tasks)
            {
            }

            public function tasks(): iterable
            {
                return $this->tasks;
            }
        };
    }
}
