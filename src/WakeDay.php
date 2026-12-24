<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La journée d'une personne à un moment donné, telle que l'application la connaît : quand elle
 * commence, quand elle finit, et si la personne dort à ce moment.
 */
final readonly class WakeDay
{
    /**
     * @param \DateTimeImmutable $start le début de sa journée : ce que l'assistant dit avant attend ce moment, et un mot gardé ne sonne pas plus tôt
     * @param \DateTimeImmutable $end   la fin de sa journée : un mot gardé qui n'a pas sonné tombe
     * @param bool               $night elle dort : seul un moment qui passe tôt réveille l'assistant, et aucun mot ne se garde pour cette heure
     */
    public function __construct(
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public bool $night = false,
    ) {
        if ($end <= $start) {
            throw new \InvalidArgumentException('La fin d\'une journée vient après son début.');
        }
    }

    /**
     * Si ce moment tombe dans la journée.
     */
    public function covers(\DateTimeImmutable $moment): bool
    {
        return $moment >= $this->start && $moment < $this->end;
    }
}
