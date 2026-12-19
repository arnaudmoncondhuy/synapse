<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\BusyTimes;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Psr\Clock\ClockInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Les créneaux libres de la personne, d'après l'agenda de l'application et ses heures ouvrées.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('find_free_slots', 'Trouve les créneaux libres de la personne entre deux jours, d\'après son agenda et ses heures ouvrées : chaque créneau rendu dure au moins la durée demandée. Pour proposer un rendez-vous, sans le prendre.', effectHints: new ToolEffectHints(readOnlyHint: true, openWorldHint: false))]
final readonly class FindFreeSlotsTool implements Labeled
{
    public static function label(): string
    {
        return 'Chercher des créneaux libres';
    }

    private const int MAX_DAYS = 31;

    private const int MAX_SLOTS = 12;

    public function __construct(
        private BusyTimes $busy,
        private WorkingHours $hours,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string $from    le premier jour, en AAAA-MM-JJ
     * @param string $to      le dernier jour, en AAAA-MM-JJ
     * @param int    $minutes la durée du rendez-vous, en minutes
     */
    public function __invoke(string $from, string $to, int $minutes = 60): string
    {
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $this->hours->timezone);
        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $this->hours->timezone);

        if (false === $first || false === $last || $last < $first) {
            return 'Les jours se donnent en AAAA-MM-JJ, le premier avant le dernier.';
        }

        if ($first->diff($last)->days >= self::MAX_DAYS) {
            $last = $first->modify('+'.(self::MAX_DAYS - 1).' days');
        }

        $minutes = max(5, $minutes);
        $end = $last->setTime(23, 59, 59);
        $slots = FreeSlots::between($first, $end, $this->hours, $this->busy->between($first, $end), $minutes, $this->clock->now());

        if ([] === $slots) {
            return \sprintf('Aucun créneau libre de %d minutes entre le %s et le %s.', $minutes, $first->format('d/m/Y'), $last->format('d/m/Y'));
        }

        $lines = array_map(fn (array $slot): string => '- '.$slot[0]->setTimezone($this->hours->timezone)->format('Y-m-d').' de '.$slot[0]->setTimezone($this->hours->timezone)->format('H:i').' à '.$slot[1]->setTimezone($this->hours->timezone)->format('H:i'), \array_slice($slots, 0, self::MAX_SLOTS));
        $more = \count($slots) > self::MAX_SLOTS ? \sprintf("\n(%d autres créneaux plus loin.)", \count($slots) - self::MAX_SLOTS) : '';

        return 'Créneaux libres (heure de '.$this->hours->timezone->getName()."):\n".implode("\n", $lines).$more;
    }
}
