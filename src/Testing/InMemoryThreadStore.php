<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Entry;
use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\Run;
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
        $this->entries[$thread->id] = [];
    }

    public function thread(string $id): ?Thread
    {
        return $this->threads[$id] ?? null;
    }

    public function saveRun(Run $run): void
    {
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

    public function append(string $threadId, string $runId, EntryKind $kind, array $payload): Entry
    {
        $now = null === $this->now ? new \DateTimeImmutable() : ($this->now)();

        $entry = new Entry($threadId, $runId, \count($this->entries[$threadId] ?? []) + 1, $kind, $payload, $now);
        $this->entries[$threadId][] = $entry;

        return $entry;
    }

    public function entries(string $threadId): array
    {
        return $this->entries[$threadId] ?? [];
    }
}
