<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Entry;
use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\LeaseLost;
use ArnaudMoncondhuy\Synapse\Run;
use ArnaudMoncondhuy\Synapse\RunAlreadyStarted;
use ArnaudMoncondhuy\Synapse\RunStatus;
use ArnaudMoncondhuy\Synapse\Thread;
use ArnaudMoncondhuy\Synapse\ThreadStore;

/**
 * Un magasin qui ne dure que le temps du processus, pour éprouver un agent sans base.
 */
final class InMemoryThreadStore implements ThreadStore
{
    /** @var array<string, Thread> */
    private array $threads = [];

    /** @var array<string, Run> */
    private array $runs = [];

    /** @var array<string, array{token: string, until: \DateTimeImmutable}> le bail de chaque travail pris en charge */
    private array $leases = [];

    /** @var array<string, list<Entry>> */
    private array $entries = [];

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now l'heure qu'il est, pour un test qui la fige
     */
    public function __construct(
        private readonly ?\Closure $now = null,
    ) {
    }

    public function openThread(Thread $thread): void
    {
        $this->threads[$thread->id] = $thread;
        $this->entries[$thread->id] ??= [];
    }

    public function thread(string $id): ?Thread
    {
        return $this->threads[$id] ?? null;
    }

    public function createRun(Run $run): void
    {
        if (null !== $run->key && null !== $this->runByKey($run->agent, $run->key)) {
            throw RunAlreadyStarted::of($run->agent, $run->key);
        }

        $this->runs[$run->id] = $run;
    }

    public function run(string $id): ?Run
    {
        return $this->runs[$id] ?? null;
    }

    public function lastRun(string $threadId): ?Run
    {
        $last = null;
        foreach ($this->runs as $run) {
            if ($run->threadId === $threadId) {
                $last = $run;
            }
        }

        return $last;
    }

    public function runByKey(string $agent, string $key): ?Run
    {
        foreach ($this->runs as $run) {
            if ($run->agent === $agent && $run->key === $key) {
                return $run;
            }
        }

        return null;
    }

    public function claim(string $runId, string $token, \DateTimeImmutable $now, \DateTimeImmutable $until): ?Run
    {
        $run = $this->runs[$runId] ?? null;
        $lease = $this->leases[$runId] ?? null;

        $free = null !== $run && (RunStatus::Pending === $run->status || (RunStatus::Running === $run->status && (null === $lease || $lease['until'] < $now)));
        if (!$free) {
            return null;
        }

        $this->leases[$runId] = ['token' => $token, 'until' => $until];

        return $this->runs[$runId] = $run->started($now);
    }

    public function claimWaiting(string $runId, string $token, \DateTimeImmutable $now, \DateTimeImmutable $until): ?Run
    {
        $run = $this->runs[$runId] ?? null;

        if (null === $run || RunStatus::AwaitingApproval !== $run->status) {
            return null;
        }

        $this->leases[$runId] = ['token' => $token, 'until' => $until];

        return $this->runs[$runId] = $run->started($now);
    }

    public function keep(Run $run, string $token, \DateTimeImmutable $until): void
    {
        $this->holding($run->id, $token);
        $this->runs[$run->id] = $run;
        $this->leases[$run->id] = ['token' => $token, 'until' => $until];
    }

    public function release(Run $run, string $token): void
    {
        $this->holding($run->id, $token);
        $this->runs[$run->id] = $run;
        unset($this->leases[$run->id]);
    }

    public function abandoned(\DateTimeImmutable $now, int $limit): array
    {
        $abandoned = [];
        foreach ($this->runs as $run) {
            $lease = $this->leases[$run->id] ?? null;
            if (RunStatus::Running === $run->status && (null === $lease || $lease['until'] < $now)) {
                $abandoned[] = $run->id;
            }
        }

        return \array_slice($abandoned, 0, $limit);
    }

    public function overdue(\DateTimeImmutable $now, int $limit): array
    {
        $overdue = [];
        foreach ($this->runs as $run) {
            if (RunStatus::AwaitingApproval === $run->status && null !== $run->waitsUntil && $run->waitsUntil < $now) {
                $overdue[] = $run->id;
            }
        }

        return \array_slice($overdue, 0, $limit);
    }

    public function spending(string $agent, \DateTimeImmutable $since): array
    {
        $runs = 0;
        $cost = 0;
        foreach ($this->runs as $run) {
            if ($run->agent === $agent && $run->createdAt >= $since) {
                ++$runs;
                $cost += $run->costMicros;
            }
        }

        return ['runs' => $runs, 'costMicros' => $cost];
    }

    public function append(string $threadId, string $runId, EntryKind $kind, array $payload, ?string $token = null): Entry
    {
        if (null !== $token) {
            $this->holding($runId, $token);
        }

        $now = null === $this->now ? new \DateTimeImmutable() : ($this->now)();

        $entry = new Entry($threadId, $runId, \count($this->entries[$threadId] ?? []) + 1, $kind, $payload, $now);
        $this->entries[$threadId][] = $entry;

        return $entry;
    }

    public function entries(string $threadId, int $after = 0): array
    {
        return \array_slice($this->entries[$threadId] ?? [], max(0, $after));
    }

    public function transactional(\Closure $work): mixed
    {
        $before = [$this->threads, $this->runs, $this->leases, $this->entries];

        try {
            return $work();
        } catch (\Throwable $failure) {
            [$this->threads, $this->runs, $this->leases, $this->entries] = $before;

            throw $failure;
        }
    }

    /**
     * Fait échoir le bail d'un travail, comme si son programme avait disparu depuis longtemps.
     */
    public function expireLease(string $runId): void
    {
        unset($this->leases[$runId]);
    }

    private function holding(string $runId, string $token): void
    {
        if (($this->leases[$runId]['token'] ?? null) !== $token) {
            throw LeaseLost::of($runId);
        }
    }
}
