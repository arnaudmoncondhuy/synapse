<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\Initiatives;

/**
 * Un journal des initiatives gardé en mémoire, pour les tests d'une application.
 */
final class InMemoryInitiatives implements Initiatives
{
    /** @var list<Initiative> */
    private array $initiatives = [];

    public function add(Initiative $initiative): void
    {
        $this->initiatives[] = $initiative;
    }

    public function lastOf(string $wake, string $account): ?\DateTimeImmutable
    {
        $last = null;

        foreach ($this->initiatives as $initiative) {
            if ($initiative->wake === $wake && $initiative->account === $account && (null === $last || $initiative->at > $last)) {
                $last = $initiative->at;
            }
        }

        return $last;
    }

    public function of(string $account, int $limit = 100): array
    {
        return \array_slice($this->newestFirst(static fn (Initiative $initiative): bool => $initiative->account === $account), 0, max(1, $limit));
    }

    public function since(string $account, \DateTimeImmutable $since, ?string $wake = null): array
    {
        return $this->newestFirst(static fn (Initiative $initiative): bool => $initiative->account === $account && $initiative->at >= $since && (null === $wake || $initiative->wake === $wake));
    }

    public function lastLooked(string $wake, string $account): ?Initiative
    {
        return $this->newestFirst(static fn (Initiative $initiative): bool => $initiative->wake === $wake && $initiative->account === $account && $initiative->looked())[0] ?? null;
    }

    public function lastSeen(string $wake, string $account): ?Initiative
    {
        return $this->newestFirst(static fn (Initiative $initiative): bool => $initiative->wake === $wake && $initiative->account === $account && null !== $initiative->seen)[0] ?? null;
    }

    /**
     * @param \Closure(Initiative): bool $keeps
     *
     * @return list<Initiative>
     */
    private function newestFirst(\Closure $keeps): array
    {
        $kept = array_values(array_filter($this->initiatives, $keeps));
        $order = array_flip(array_map(static fn (Initiative $initiative): string => $initiative->id, $this->initiatives));
        usort($kept, static fn (Initiative $a, Initiative $b): int => [$b->at, $order[$b->id]] <=> [$a->at, $order[$a->id]]);

        return $kept;
    }
}
