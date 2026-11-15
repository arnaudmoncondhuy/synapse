<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un travail vient d'atteindre un état de fin : terminé, arrêté par un plafond, ou en panne.
 *
 * L'application s'y abonne pour prévenir quelqu'un, ou pour ranger ce que l'agent a rendu.
 */
final readonly class RunFinished
{
    public function __construct(
        public Run $run,
    ) {
    }
}
