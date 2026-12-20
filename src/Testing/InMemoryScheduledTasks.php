<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;

/**
 * Les tâches posées par l'assistant, gardées en mémoire, pour les tests d'une application.
 */
final class InMemoryScheduledTasks implements ScheduledTasks
{
    /** @var array<string, ScheduledTask> */
    private array $tasks = [];

    public function add(ScheduledTask $task): void
    {
        $this->tasks[$task->id] = $task;
    }

    public function find(string $id): ?ScheduledTask
    {
        return $this->tasks[$id] ?? null;
    }

    public function due(\DateTimeImmutable $now, int $limit = 50): array
    {
        $due = array_values(array_filter($this->tasks, static fn (ScheduledTask $task): bool => ScheduledTaskState::Active === $task->state && null !== $task->nextAt && $task->nextAt <= $now));
        usort($due, static fn (ScheduledTask $a, ScheduledTask $b): int => [$a->nextAt, $a->id] <=> [$b->nextAt, $b->id]);

        return \array_slice($due, 0, max(1, $limit));
    }

    public function claim(string $id, \DateTimeImmutable $due, ?\DateTimeImmutable $next, \DateTimeImmutable $now): bool
    {
        $task = $this->tasks[$id] ?? null;

        if (null === $task || ScheduledTaskState::Active !== $task->state || $task->nextAt?->getTimestamp() !== $due->getTimestamp()) {
            return false;
        }

        $this->tasks[$id] = self::with($task, nextAt: $next, state: null === $next ? ScheduledTaskState::Done : ScheduledTaskState::Active, lastAt: $now, passes: $task->passes + 1);

        return true;
    }

    public function finish(string $id, InitiativeOutcome $outcome): void
    {
        if (isset($this->tasks[$id])) {
            $this->tasks[$id] = self::with($this->tasks[$id], lastOutcome: $outcome->value);
        }
    }

    public function stop(string $id, string $by, \DateTimeImmutable $at, ?string $account = null): bool
    {
        $task = $this->tasks[$id] ?? null;

        if (null === $task || ScheduledTaskState::Active !== $task->state || (null !== $account && $task->account !== $account)) {
            return false;
        }

        $this->tasks[$id] = self::with($task, nextAt: null, state: ScheduledTaskState::Stopped, stoppedAt: $at, stoppedBy: $by);

        return true;
    }

    public function latest(int $limit = 100): array
    {
        return $this->ranked(array_values($this->tasks), $limit);
    }

    public function of(string $account, int $limit = 100): array
    {
        return $this->ranked(array_values(array_filter($this->tasks, static fn (ScheduledTask $task): bool => $task->account === $account)), $limit);
    }

    public function activeCount(string $account): int
    {
        return \count(array_filter($this->tasks, static fn (ScheduledTask $task): bool => $task->account === $account && ScheduledTaskState::Active === $task->state));
    }

    public function postedSince(string $account, \DateTimeImmutable $since): int
    {
        return \count(array_filter($this->tasks, static fn (ScheduledTask $task): bool => $task->account === $account && $task->createdAt >= $since));
    }

    /**
     * @param list<ScheduledTask> $tasks
     *
     * @return list<ScheduledTask>
     */
    private function ranked(array $tasks, int $limit): array
    {
        usort($tasks, static function (ScheduledTask $a, ScheduledTask $b): int {
            $active = (ScheduledTaskState::Active !== $a->state) <=> (ScheduledTaskState::Active !== $b->state);

            if (0 !== $active) {
                return $active;
            }

            return ScheduledTaskState::Active === $a->state ? $a->nextAt <=> $b->nextAt : $b->createdAt <=> $a->createdAt;
        });

        return \array_slice($tasks, 0, max(1, $limit));
    }

    private static function with(
        ScheduledTask $task,
        \DateTimeImmutable|false|null $nextAt = false,
        ?ScheduledTaskState $state = null,
        ?\DateTimeImmutable $lastAt = null,
        ?int $passes = null,
        ?string $lastOutcome = null,
        ?\DateTimeImmutable $stoppedAt = null,
        ?string $stoppedBy = null,
    ): ScheduledTask {
        return new ScheduledTask(
            $task->id,
            $task->account,
            $task->conversation,
            $task->subject,
            $task->purpose,
            $task->title,
            $task->instruction,
            $task->every,
            false === $nextAt ? $task->nextAt : $nextAt,
            $state ?? $task->state,
            $task->createdAt,
            $task->run,
            $passes ?? $task->passes,
            $lastAt ?? $task->lastAt,
            $lastOutcome ?? $task->lastOutcome,
            $stoppedAt ?? $task->stoppedAt,
            $stoppedBy ?? $task->stoppedBy,
        );
    }
}
