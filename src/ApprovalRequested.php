<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un travail vient de s'arrêter sur un geste qui attend la décision d'une personne.
 *
 * L'application s'y abonne pour prévenir qui peut décider.
 */
final readonly class ApprovalRequested
{
    public function __construct(
        public Run $run,
        public Approval $approval,
    ) {
    }
}
