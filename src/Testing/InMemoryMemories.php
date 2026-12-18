<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Memories;
use ArnaudMoncondhuy\Synapse\Memory;
use ArnaudMoncondhuy\Synapse\MemoryScope;

/**
 * Des notes de l'assistant gardées en mémoire, pour les tests d'une application.
 */
final class InMemoryMemories implements Memories
{
    /** @var array<string, Memory> */
    private array $memories = [];

    public function add(Memory $memory): void
    {
        $this->memories[$memory->id] = $memory;
    }

    public function recall(?string $account, ?string $subject, int $limit = Memory::RECALLED): array
    {
        return $this->newestFirst(static fn (Memory $memory): bool => (MemoryScope::Person === $memory->scope && null !== $account && $memory->account === $account)
            || (MemoryScope::Subject === $memory->scope && null !== $subject && $memory->subject === $subject), $limit);
    }

    public function of(string $account): array
    {
        return $this->newestFirst(static fn (Memory $memory): bool => self::belongsTo($memory, $account), \PHP_INT_MAX);
    }

    public function forget(string $id, string $account): bool
    {
        if (!isset($this->memories[$id]) || !self::belongsTo($this->memories[$id], $account)) {
            return false;
        }

        unset($this->memories[$id]);

        return true;
    }

    private static function belongsTo(Memory $memory, string $account): bool
    {
        return MemoryScope::Person === $memory->scope ? $memory->account === $account : $memory->author === $account;
    }

    /**
     * @param \Closure(Memory): bool $kept
     *
     * @return list<Memory>
     */
    private function newestFirst(\Closure $kept, int $limit): array
    {
        $memories = array_values(array_filter($this->memories, $kept));
        usort($memories, static fn (Memory $a, Memory $b): int => [$b->at, $b->id] <=> [$a->at, $a->id]);

        return \array_slice($memories, 0, max(0, $limit));
    }
}
