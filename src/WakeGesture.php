<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que la réflexion d'un réveil à deux étages décide, par l'outil « decide ».
 */
enum WakeGesture: string
{
    /** Dire une chose à la personne, maintenant. */
    case Say = 'say';

    /** Lui poser une question, avec quelques réponses probables. */
    case Ask = 'ask';

    /** Garder un mot pour plus tard : une heure du jour, ou le départ d'un lieu. */
    case Keep = 'keep';

    /** Ne rien faire. */
    case Nothing = 'nothing';

    /**
     * Si ce geste dit quelque chose à la personne.
     */
    public function speaks(): bool
    {
        return self::Nothing !== $this;
    }
}
