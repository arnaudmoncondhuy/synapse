<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où en est un travail.
 *
 * Un plafond atteint est un état de fin comme un autre : rien n'est perdu, et le fil peut
 * reprendre par un nouveau travail.
 */
enum RunStatus: string
{
    /** Créé, pas encore commencé. */
    case Pending = 'pending';

    /** Un pas est en cours, ou l'a été quand son programme a disparu. */
    case Running = 'running';

    /** Un geste attend la décision d'une personne. Le travail repart quand elle l'a donnée. */
    case AwaitingApproval = 'awaiting_approval';

    /** Le modèle a rendu sa réponse. */
    case Completed = 'completed';

    /** Un plafond de coût, de pas ou de durée a arrêté le travail. */
    case LimitReached = 'limit_reached';

    /** Une erreur a arrêté le travail. */
    case Failed = 'failed';

    /** La décision attendue n'est jamais venue : le geste n'a pas été fait, et le travail ne repart pas. */
    case Cancelled = 'cancelled';

    /**
     * Vrai quand le travail ne bougera plus.
     */
    public function isFinished(): bool
    {
        return self::Completed === $this || self::LimitReached === $this || self::Failed === $this || self::Cancelled === $this;
    }

    /**
     * Vrai quand le fil peut repartir de là où ce travail s'est arrêté.
     */
    public function canBeResumed(): bool
    {
        return self::LimitReached === $this || self::Failed === $this;
    }
}
