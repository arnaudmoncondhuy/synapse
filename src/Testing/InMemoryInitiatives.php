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
        $mine = array_values(array_filter($this->initiatives, static fn (Initiative $initiative): bool => $initiative->account === $account));
        usort($mine, static fn (Initiative $a, Initiative $b): int => $b->at <=> $a->at);

        return \array_slice($mine, 0, max(1, $limit));
    }
}
