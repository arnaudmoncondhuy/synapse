<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Schedule;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\TaskRunner;
use ArnaudMoncondhuy\Synapse\TaskSample;
use ArnaudMoncondhuy\Synapse\TaskShowcase;

/**
 * Les tâches que l'application déclare, rassemblées, avec leurs exécutants et ce qu'elles
 * envoient. Un test de l'application la lit pour comparer ses déclarations à son code.
 */
final class TaskBook
{
    /** @var list<Task>|null */
    private ?array $tasks = null;

    /**
     * @param iterable<TaskList>         $lists
     * @param iterable<TaskRunner>       $runners
     * @param iterable<TaskShowcase>     $showcases
     * @param class-string<Purpose>|null $purposes  l'énumération des usages de l'application
     */
    public function __construct(
        private readonly iterable $lists = [],
        private readonly iterable $runners = [],
        private readonly iterable $showcases = [],
        private readonly ?string $purposes = null,
    ) {
    }

    /**
     * Les tâches déclarées, dans l'ordre de leurs listes ; un nom en double ne compte qu'une fois.
     *
     * @return list<Task>
     */
    public function all(): array
    {
        if (null === $this->tasks) {
            $tasks = [];

            foreach ($this->lists as $list) {
                foreach ($list->tasks() as $task) {
                    $tasks[$task->name] ??= $task;
                }
            }

            $this->tasks = array_values($tasks);
        }

        return $this->tasks;
    }

    public function find(string $name): ?Task
    {
        foreach ($this->all() as $task) {
            if ($task->name === $name) {
                return $task;
            }
        }

        return null;
    }

    /**
     * L'exécutant que l'application donne à cette tâche, ou nul quand elle la lance elle-même.
     */
    public function runnerOf(string $name): ?TaskRunner
    {
        foreach ($this->runners as $runner) {
            if ($runner->task() === $name) {
                return $runner;
            }
        }

        return null;
    }

    /**
     * Ce que la tâche envoie, d'après le premier service de l'application qui en dit quelque chose.
     */
    public function sampleOf(Task $task): ?TaskSample
    {
        foreach ($this->showcases as $showcase) {
            $sample = $showcase->show($task);

            if (null !== $sample) {
                return $sample;
            }
        }

        return null;
    }

    /**
     * Ce que les déclarations ont de faux, en français : une expression cron qui ne se lit pas,
     * un nom en double, un usage d'une autre énumération, un exécutant sans tâche ou sans horloge.
     *
     * @return list<string>
     */
    public function faults(): array
    {
        $faults = [];
        $seen = [];

        foreach ($this->lists as $list) {
            foreach ($list->tasks() as $task) {
                if (isset($seen[$task->name])) {
                    $faults[] = \sprintf('La tâche « %s » est déclarée deux fois : la seconde ne compte pas.', $task->name);
                }

                $seen[$task->name] = true;

                if (null !== $this->purposes && !$task->purpose instanceof $this->purposes) {
                    $faults[] = \sprintf('La tâche « %s » nomme un usage que %s ne déclare pas.', $task->name, $this->purposes);
                }

                foreach ($task->triggers as $trigger) {
                    if (null !== $trigger->cron && !Timing::validCron($trigger->cron)) {
                        $faults[] = \sprintf('La tâche « %s » a une expression cron qui ne se lit pas : « %s ».', $task->name, $trigger->cron);
                    }
                }
            }
        }

        foreach ($this->runners as $runner) {
            $task = $this->find($runner->task());

            if (null === $task) {
                $faults[] = \sprintf('Un exécutant fait passer « %s », qu\'aucune tâche ne déclare.', $runner->task());
            } elseif ([] === $task->clockTriggers()) {
                $faults[] = \sprintf('La tâche « %s » a un exécutant mais aucune horloge : rien ne la ferait passer.', $task->name);
            }
        }

        return $faults;
    }
}
