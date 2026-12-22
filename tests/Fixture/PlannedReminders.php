<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Planned;
use ArnaudMoncondhuy\Synapse\PlannedSource;

/**
 * Les rappels d'une application : un pour anne, qui ne s'arrête pas, et une veille sans heure.
 */
final class PlannedReminders implements PlannedSource
{
    /** @var list<array{string, string}> */
    public array $asked = [];

    public function name(): string
    {
        return 'reminder';
    }

    public function planned(string $account, \DateTimeImmutable $now): iterable
    {
        if ('anne' === $account) {
            yield new Planned('reminder', 'veille', 'La veille du colis', frequency: 'tous les 3 jours');
            yield new Planned('reminder', 'dentiste', 'Le dentiste', $now->modify('+1 hour'));
        }
    }

    public function stop(string $account, string $id, \DateTimeImmutable $now): bool
    {
        $this->asked[] = [$account, $id];

        return false;
    }
}
