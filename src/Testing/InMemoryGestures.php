<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\GestureMade;
use ArnaudMoncondhuy\Synapse\Gestures;

/**
 * Les gestes comptés en mémoire, pour les tests d'une application.
 */
final class InMemoryGestures implements Gestures
{
    /** @var list<GestureMade> */
    private array $made = [];

    public function add(GestureMade $gesture): void
    {
        $this->made[] = $gesture;
    }

    public function countSince(string $gesture, ?string $account, \DateTimeImmutable $since): int
    {
        return \count(array_filter($this->made, static fn (GestureMade $made): bool => $made->gesture === $gesture && $made->account === $account && $made->doneAt >= $since));
    }

    public function countsSince(string $gesture, \DateTimeImmutable $since): array
    {
        $counts = [];

        foreach ($this->made as $made) {
            if ($made->gesture === $gesture && $made->doneAt >= $since) {
                $counts[$made->account ?? ''] = ($counts[$made->account ?? ''] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
