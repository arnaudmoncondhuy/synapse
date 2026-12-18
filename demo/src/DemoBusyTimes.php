<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\BusyTimes;
use Psr\Clock\ClockInterface;

/**
 * L'agenda de l'atelier : quelques rendez-vous déjà pris les jours qui viennent, pour que l'outil
 * des créneaux libres ait de quoi chercher.
 */
final readonly class DemoBusyTimes implements BusyTimes
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function between(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $tomorrow = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->modify('tomorrow');
        $busy = [];

        foreach (Workshop::APPOINTMENTS as [$day, $start, $end]) {
            $date = $tomorrow->modify(\sprintf('+%d days', $day));
            $busy[] = [$date->setTime($start, 0), $date->setTime($end, 0)];
        }

        return array_values(array_filter($busy, static fn (array $moment): bool => $moment[1] > $from && $moment[0] < $to));
    }
}
