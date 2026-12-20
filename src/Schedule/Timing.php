<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Schedule;

use ArnaudMoncondhuy\Synapse\Trigger;
use Cron\CronExpression;

/**
 * Les heures d'une tâche, dans le fuseau de l'application : le prochain passage d'un déclencheur,
 * le dernier qu'il prévoyait, et leur lecture en mots de tous les jours.
 */
final readonly class Timing
{
    private const array DAYS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

    private const array MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(
        public \DateTimeZone $zone = new \DateTimeZone('UTC'),
    ) {
    }

    public static function validCron(string $expression): bool
    {
        return CronExpression::isValidExpression($expression);
    }

    /**
     * Le prochain passage du déclencheur, strictement après ce moment ; nul pour un événement.
     */
    public function next(Trigger $trigger, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (null !== $trigger->cron) {
            if (!self::validCron($trigger->cron)) {
                return null;
            }

            $next = new CronExpression($trigger->cron)->getNextRunDate($now->setTimezone($this->zone), 0, false, $this->zone->getName());

            return \DateTimeImmutable::createFromInterface($next)->setTimezone($now->getTimezone());
        }

        if (null !== $trigger->every) {
            [$anchor, $seconds] = $this->grid($trigger->every, $now);
            $steps = intdiv($now->getTimestamp() - $anchor, $seconds) + 1;

            return $now->setTimestamp($anchor + $steps * $seconds);
        }

        return null;
    }

    /**
     * Le dernier passage que le déclencheur prévoyait, à ce moment ou avant ; nul pour un événement.
     */
    public function previous(Trigger $trigger, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (null !== $trigger->cron) {
            if (!self::validCron($trigger->cron)) {
                return null;
            }

            $previous = new CronExpression($trigger->cron)->getPreviousRunDate($now->setTimezone($this->zone), 0, true, $this->zone->getName());

            return \DateTimeImmutable::createFromInterface($previous)->setTimezone($now->getTimezone());
        }

        if (null !== $trigger->every) {
            [$anchor, $seconds] = $this->grid($trigger->every, $now);
            $steps = intdiv($now->getTimestamp() - $anchor, $seconds);

            return $now->setTimestamp($anchor + $steps * $seconds);
        }

        return null;
    }

    /**
     * Le passage qui suit celui prévu à `$due` pour une tâche répétée, après ce moment : les
     * passages manqués pendant que rien ne tournait ne se rattrapent pas un à un.
     */
    public function following(\DateTimeImmutable $due, string $every, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $interval = new \DateInterval($every);
        $next = $due->setTimezone($this->zone);

        for ($step = 0; $step < 10_000 && $next <= $now; ++$step) {
            $next = $next->add($interval);
        }

        if ($next <= $now) {
            $next = $now->setTimezone($this->zone)->add($interval);
        }

        return $next->setTimezone($due->getTimezone());
    }

    /**
     * Ce que dit un déclencheur horloge, en mots : « chaque jour à 0 h 05 », « toutes les 15 minutes ».
     */
    public function describe(Trigger $trigger): string
    {
        return match (true) {
            null !== $trigger->cron => self::cron($trigger->cron),
            null !== $trigger->every => self::interval($trigger->every),
            default => $trigger->sentence ?? 'quand « '.$trigger->event.' » arrive',
        };
    }

    /**
     * Un moment, lu depuis maintenant : « aujourd'hui à 14 h 05 », « demain à 0 h 05 »,
     * « samedi 20 décembre à 9 h 00 ».
     */
    public function moment(\DateTimeImmutable $at, \DateTimeImmutable $now): string
    {
        $local = $at->setTimezone($this->zone);
        $today = $now->setTimezone($this->zone)->setTime(0, 0);
        $days = (int) round(($local->setTime(0, 0)->getTimestamp() - $today->getTimestamp()) / 86_400);
        $time = self::time((int) $local->format('G'), (int) $local->format('i'));

        return match ($days) {
            0 => 'aujourd\'hui à '.$time,
            1 => 'demain à '.$time,
            -1 => 'hier à '.$time,
            default => \sprintf('%s %d%s %s%s à %s', self::DAYS[(int) $local->format('w')], (int) $local->format('j'), '1' === $local->format('j') ? 'er' : '', self::MONTHS[(int) $local->format('n') - 1], $local->format('Y') === $today->format('Y') ? '' : ' '.$local->format('Y'), $time),
        };
    }

    /**
     * Une durée ISO 8601 en mots : « toutes les 2 heures », « chaque jour ».
     */
    public static function interval(string $every): string
    {
        return Trigger::inWords($every);
    }

    /**
     * Une expression cron en mots ; une forme trop rare pour se dire simplement reste en toutes
     * lettres.
     */
    public static function cron(string $expression): string
    {
        $fields = explode(' ', trim((string) preg_replace('/\s+/', ' ', Trigger::MACROS[strtolower(trim($expression))] ?? $expression)));
        $raw = 'selon l\'expression cron « '.$expression.' »';

        if (5 !== \count($fields)) {
            return $raw;
        }

        [$minute, $hour, $dom, $month, $dow] = $fields;
        $minutes = self::expand($minute, 0, 59);
        $hours = self::expand($hour, 0, 23);
        $days = self::expand($dom, 1, 31);
        $weekdays = self::expand($dow, 0, 7);

        if (null === $minutes || null === $hours || null === $days || null === $weekdays || '*' !== $month || ('*' !== $dom && '*' !== $dow)) {
            return $raw;
        }

        $weekdays = array_values(array_unique(array_map(static fn (int $day): int => 7 === $day ? 0 : $day, $weekdays)));
        $when = match (true) {
            '*' !== $dow && 7 !== \count($weekdays) => self::weekdays($weekdays),
            '*' !== $dom && 31 !== \count($days) => self::list(array_map(static fn (int $day): string => 'le '.$day.(1 === $day ? 'er' : ''), $days)).' de chaque mois',
            default => null,
        };

        if ('*' === $hour) {
            $cadence = self::minutes($minutes);

            return null === $when ? $cadence : $when.', '.$cadence;
        }

        if (60 === \count($minutes)) {
            return $raw;
        }

        if (\count($hours) * \count($minutes) <= 6) {
            $times = [];

            foreach ($hours as $each) {
                foreach ($minutes as $at) {
                    $times[] = self::time($each, $at);
                }
            }

            return ($when ?? 'chaque jour').' à '.self::list($times);
        }

        $step = self::step($hours, 23);

        if (null !== $step && 1 === \count($minutes)) {
            return ($when ?? 'chaque jour').\sprintf(', toutes les %d heures à la minute %d', $step, $minutes[0]);
        }

        return $raw;
    }

    /**
     * @param list<int> $minutes
     */
    private static function minutes(array $minutes): string
    {
        if (60 === \count($minutes)) {
            return 'chaque minute';
        }

        if (1 === \count($minutes)) {
            return 'chaque heure, à la minute '.$minutes[0];
        }

        $step = self::step($minutes, 59);

        if (null !== $step) {
            return 0 === $minutes[0] ? \sprintf('toutes les %d minutes', $step) : \sprintf('toutes les %d minutes, aux minutes %s', $step, self::list(array_map('strval', $minutes)));
        }

        return 'chaque heure, aux minutes '.self::list(array_map('strval', $minutes));
    }

    /**
     * Le pas d'une suite régulière qui commence avant son pas et va jusqu'au bout du champ.
     *
     * @param list<int> $values
     */
    private static function step(array $values, int $last): ?int
    {
        if (\count($values) < 2) {
            return null;
        }

        $step = $values[1] - $values[0];

        if ($step < 1 || $values[0] >= $step || $values !== range($values[0], $last, $step)) {
            return null;
        }

        return $step;
    }

    /**
     * @param list<int> $days de 0 (dimanche) à 6
     */
    private static function weekdays(array $days): string
    {
        $order = array_map(static fn (int $day): int => 0 === $day ? 7 : $day, $days);
        sort($order);

        if (\count($order) >= 3 && $order === range($order[0], $order[\count($order) - 1])) {
            return \sprintf('du %s au %s', self::DAYS[$order[0] % 7], self::DAYS[$order[\count($order) - 1] % 7]);
        }

        return 1 === \count($order) ? 'chaque '.self::DAYS[$order[0] % 7] : self::list(array_map(static fn (int $day): string => 'le '.self::DAYS[$day % 7], $order));
    }

    /**
     * Les valeurs d'un champ cron, dans l'ordre ; nul pour ce qui ne se lit pas ici (un nom de jour).
     *
     * @return list<int>|null
     */
    private static function expand(string $field, int $min, int $max): ?array
    {
        $values = [];

        foreach (explode(',', $field) as $part) {
            if (1 !== preg_match('#^(\*|(\d+)(?:-(\d+))?)(?:/(\d+))?$#', $part, $found)) {
                return null;
            }

            $from = '*' === $found[1] ? $min : (int) ($found[2] ?? $min);
            $to = '*' === $found[1] ? $max : (isset($found[3]) && '' !== $found[3] ? (int) $found[3] : (isset($found[4]) ? $max : $from));
            $step = isset($found[4]) ? (int) $found[4] : 1;

            if ($from < $min || $to > $max || $from > $to || $step < 1) {
                return null;
            }

            foreach (range($from, $to, $step) as $value) {
                $values[] = $value;
            }
        }

        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    /**
     * @param list<string> $items
     */
    private static function list(array $items): string
    {
        if (\count($items) <= 1) {
            return implode('', $items);
        }

        $last = array_pop($items);

        return implode(', ', $items).' et '.$last;
    }

    private static function time(int $hour, int $minute): string
    {
        return \sprintf('%d h %02d', $hour, $minute);
    }

    /**
     * Le début de la grille d'un intervalle (minuit, ou le lundi pour plus d'un jour) et son pas.
     *
     * @return array{int, int}
     */
    private function grid(string $every, \DateTimeImmutable $now): array
    {
        $seconds = max(60, Trigger::seconds($every) ?? 60);
        $local = $now->setTimezone($this->zone)->setTime(0, 0);

        if ($seconds > 86_400) {
            $local = $local->modify('monday this week');
        }

        return [$local->getTimestamp(), $seconds];
    }
}
