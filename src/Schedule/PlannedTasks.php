<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Schedule;

use ArnaudMoncondhuy\Synapse\Planned;
use ArnaudMoncondhuy\Synapse\PlannedSource;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\Trigger;

/**
 * Les tâches que l'assistant a posées pour une personne et qui passeront encore.
 */
final readonly class PlannedTasks implements PlannedSource
{
    public const string NAME = 'task';

    /** Le plus de tâches lues : celles en cours viennent les premières. */
    private const int READ = 200;

    public function __construct(
        private ScheduledTasks $tasks,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function planned(string $account, \DateTimeImmutable $now): iterable
    {
        foreach ($this->tasks->of($account, self::READ) as $task) {
            if (ScheduledTaskState::Active === $task->state) {
                yield new Planned(self::NAME, $task->id, $task->title, $task->nextAt, null === $task->every ? null : Trigger::inWords($task->every), stoppable: true);
            }
        }
    }

    public function stop(string $account, string $id, \DateTimeImmutable $now): bool
    {
        return $this->tasks->stop($id, $account, $now, $account);
    }
}
