<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Burst;
use ArnaudMoncondhuy\Synapse\Bursts;

/**
 * Les rafales en mémoire, pour les tests d'une application.
 */
final class InMemoryBursts implements Bursts
{
    /** @var array<string, Burst> */
    private array $bursts = [];

    private int $tickets = 0;

    public function note(string $key, \DateTimeImmutable $at): string
    {
        $ticket = \sprintf('ticket-%d', ++$this->tickets);
        $this->bursts[$key] = new Burst($key, $ticket, $this->bursts[$key]->startedAt ?? $at, $at);

        return $ticket;
    }

    public function pass(string $key, string $ticket, \DateTimeImmutable $now, ?int $longest = null): bool
    {
        $burst = $this->bursts[$key] ?? null;

        if (null === $burst) {
            return false;
        }

        if ($burst->ticket === $ticket) {
            unset($this->bursts[$key]);

            return true;
        }

        if (null === $longest || $burst->startedAt > $now->modify(\sprintf('-%d seconds', $longest))) {
            return false;
        }

        $this->bursts[$key] = new Burst($key, $burst->ticket, $now, $burst->requestedAt);

        return true;
    }

    public function get(string $key): ?Burst
    {
        return $this->bursts[$key] ?? null;
    }
}
