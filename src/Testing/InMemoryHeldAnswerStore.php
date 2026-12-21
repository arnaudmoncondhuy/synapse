<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\HeldAnswer;
use ArnaudMoncondhuy\Synapse\HeldAnswerStore;

/**
 * Les réponses gardées, en mémoire.
 */
final class InMemoryHeldAnswerStore implements HeldAnswerStore
{
    /** @var array<string, HeldAnswer> */
    private array $held = [];

    public function hold(HeldAnswer $held): void
    {
        $this->held[$held->key] = $held;
    }

    public function find(string $key): ?HeldAnswer
    {
        return $this->held[$key] ?? null;
    }

    public function take(string $key, ?string $account, \DateTimeImmutable $now): ?HeldAnswer
    {
        $held = $this->held[$key] ?? null;

        if (null === $held || !$held->belongsTo($account) || !$held->stillHeldAt($now)) {
            return null;
        }

        unset($this->held[$key]);

        return $held;
    }

    public function drop(string $key): void
    {
        unset($this->held[$key]);
    }

    public function dropExpired(\DateTimeImmutable $now): void
    {
        $this->held = array_filter($this->held, static fn (HeldAnswer $held): bool => $held->stillHeldAt($now));
    }
}
