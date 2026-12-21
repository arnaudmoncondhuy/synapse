<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\Facts;
use ArnaudMoncondhuy\Synapse\FactStatus;
use ArnaudMoncondhuy\Synapse\MemoryScope;

/**
 * Des faits gardés en mémoire, pour les tests d'une application : les mêmes réponses que la table
 * du paquet.
 */
final class InMemoryFacts implements Facts
{
    /** @var array<string, Fact> */
    private array $facts = [];

    public function save(Fact $fact): void
    {
        $this->facts[$fact->id] = $fact;
    }

    public function get(string $id): ?Fact
    {
        return $this->facts[strtolower($id)] ?? null;
    }

    public function ofAccount(string $account, bool $closedToo = false): array
    {
        $facts = array_values(array_filter($this->facts, static fn (Fact $fact): bool => $fact->belongsTo($account) && ($closedToo || !$fact->isClosed())));
        usort($facts, static fn (Fact $a, Fact $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        return $facts;
    }

    public function recall(?string $account, ?string $subject, int $limit): array
    {
        $facts = array_values(array_filter($this->facts, static fn (Fact $fact): bool => !$fact->isClosed() && FactStatus::Rejected !== $fact->status
            && ((MemoryScope::Person === $fact->scope && null !== $account && $fact->account === $account)
                || (MemoryScope::Subject === $fact->scope && null !== $subject && $fact->subject === $subject))));
        usort($facts, static fn (Fact $a, Fact $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return \array_slice($facts, 0, max(0, $limit));
    }

    public function saying(string $statement, ?string $account, ?string $subject = null): ?Fact
    {
        $plain = Fact::plain($statement);
        $same = array_values(array_filter($this->facts, static fn (Fact $fact): bool => !$fact->isClosed() && Fact::plain($fact->statement) === $plain
            && (null === $subject ? MemoryScope::Person === $fact->scope && $fact->account === $account : MemoryScope::Subject === $fact->scope && $fact->subject === $subject)));
        usort($same, static fn (Fact $a, Fact $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        foreach ($same as $fact) {
            if (FactStatus::Rejected === $fact->status) {
                return $fact;
            }
        }

        return $same[0] ?? null;
    }
}
