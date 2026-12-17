<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

/**
 * Les heures où un rendez-vous peut se prendre : quels jours, de quelle heure à quelle heure, dans
 * quel fuseau.
 */
final readonly class WorkingHours
{
    /**
     * @param list<int> $days les jours ouvrés, du lundi (1) au dimanche (7)
     * @param string    $from l'heure d'ouverture, en HH:MM
     * @param string    $to   l'heure de fermeture, en HH:MM
     */
    public function __construct(
        public \DateTimeZone $timezone,
        public array $days = [1, 2, 3, 4, 5],
        public string $from = '09:00',
        public string $to = '18:00',
    ) {
        foreach ([$from, $to] as $time) {
            if (1 !== preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                throw new \InvalidArgumentException(\sprintf('« %s » n\'est pas une heure HH:MM.', $time));
            }
        }

        if ($from >= $to) {
            throw new \InvalidArgumentException('L\'heure de fermeture doit suivre celle d\'ouverture.');
        }
    }

    /**
     * Les heures ouvrées de ce jour, ou rien s'il est chômé.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}|null
     */
    public function of(\DateTimeImmutable $day): ?array
    {
        $day = $day->setTimezone($this->timezone);

        if (!\in_array((int) $day->format('N'), $this->days, true)) {
            return null;
        }

        [$fromHour, $fromMinute] = array_map(intval(...), explode(':', $this->from));
        [$toHour, $toMinute] = array_map(intval(...), explode(':', $this->to));

        return [$day->setTime($fromHour, $fromMinute), $day->setTime($toHour, $toMinute)];
    }
}
