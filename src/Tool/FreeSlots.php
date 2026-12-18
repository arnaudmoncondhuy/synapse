<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

/**
 * Les créneaux libres d'une période : les heures ouvrées, moins ce qui est déjà pris et ce qui
 * est déjà passé. Un créneau du jour même commence au quart d'heure qui suit l'instant présent.
 */
final class FreeSlots
{
    /**
     * @param list<array{\DateTimeImmutable, \DateTimeImmutable}> $busy
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}> les créneaux d'au moins cette durée, dans l'ordre
     */
    public static function between(\DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay, WorkingHours $hours, array $busy, int $minutes, \DateTimeImmutable $now): array
    {
        usort($busy, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $slots = [];
        $quarter = 15 * 60;
        $now = $now->setTimestamp((int) ceil($now->getTimestamp() / $quarter) * $quarter);

        for ($day = $firstDay->setTimezone($hours->timezone)->setTime(0, 0); $day <= $lastDay; $day = $day->modify('+1 day')) {
            $open = $hours->of($day);

            if (null === $open) {
                continue;
            }

            $start = max($open[0], $now);

            foreach ($busy as [$busyFrom, $busyTo]) {
                if ($busyTo <= $start || $busyFrom >= $open[1]) {
                    continue;
                }

                if ($busyFrom > $start) {
                    $slots[] = [$start, min($busyFrom, $open[1])];
                }

                $start = max($start, $busyTo);
            }

            if ($start < $open[1]) {
                $slots[] = [$start, $open[1]];
            }
        }

        return array_values(array_filter($slots, static fn (array $slot): bool => $slot[1]->getTimestamp() - $slot[0]->getTimestamp() >= $minutes * 60));
    }
}
