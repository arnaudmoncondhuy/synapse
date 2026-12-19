<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Comment s'est fini un passage d'un réveil.
 */
enum InitiativeOutcome: string
{
    /** L'assistant a écrit à la personne. */
    case Spoke = 'spoke';

    /** Il a regardé, et rien ne méritait d'être dit. */
    case Silent = 'silent';

    /** Il n'y avait rien à regarder : aucun appel n'est parti. */
    case Nothing = 'nothing';

    /** Un plafond a arrêté le passage avant qu'il ne réponde. */
    case Braked = 'braked';

    /** Le passage a échoué. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Spoke => 'A écrit',
            self::Silent => 'S\'est tu',
            self::Nothing => 'Rien à regarder',
            self::Braked => 'Arrêté par une limite de dépense',
            self::Failed => 'Échec',
        };
    }
}
