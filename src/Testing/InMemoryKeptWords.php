<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\KeptWord;
use ArnaudMoncondhuy\Synapse\KeptWords;

/**
 * Des mots gardés en mémoire, pour les tests d'une application.
 */
final class InMemoryKeptWords implements KeptWords
{
    /** @var array<string, KeptWord> */
    private array $words = [];

    public function keep(KeptWord $word): void
    {
        $this->words[$word->id] = $word;
    }

    public function waiting(string $account): array
    {
        return array_values(array_filter($this->words, static fn (KeptWord $word): bool => $word->account === $account && $word->waits()));
    }

    public function due(\DateTimeImmutable $now): array
    {
        return array_values(array_filter($this->words, static fn (KeptWord $word): bool => $word->waits() && ((null !== $word->ringAt && $word->ringAt <= $now) || $word->until <= $now)));
    }

    public function leaving(string $account, string $place): array
    {
        return array_values(array_filter($this->words, static fn (KeptWord $word): bool => $word->account === $account && $word->leaving === $place && $word->waits()));
    }

    public function claim(string $id, \DateTimeImmutable $now): bool
    {
        $word = $this->words[$id] ?? null;

        if (null === $word || !$word->waits()) {
            return false;
        }

        $this->words[$id] = new KeptWord($word->id, $word->wake, $word->account, $word->initiative, $word->text, $word->keptAt, $word->ringAt, $word->leaving, $word->about, $word->until, $now);

        return true;
    }

    public function fall(string $id, \DateTimeImmutable $now, string $reason): bool
    {
        $word = $this->words[$id] ?? null;

        if (null === $word || !$word->waits()) {
            return false;
        }

        $this->words[$id] = new KeptWord($word->id, $word->wake, $word->account, $word->initiative, $word->text, $word->keptAt, $word->ringAt, $word->leaving, $word->about, $word->until, null, $now, $reason);

        return true;
    }

    public function since(string $account, \DateTimeImmutable $since): array
    {
        $mine = array_values(array_filter($this->words, static fn (KeptWord $word): bool => $word->account === $account && $word->keptAt >= $since));

        return array_reverse($mine);
    }
}
