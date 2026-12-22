<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où en est un travail suivi après un pas.
 */
enum WorkState: string
{
    /** Fini : le résultat est pour la personne. */
    case Done = 'done';

    /** Pas encore fini : un autre pas le reprendra. */
    case Still = 'still';

    /** Il manque une chose que seule la personne peut donner. */
    case Waiting = 'waiting';

    /** Il ne se fera pas. */
    case Failed = 'failed';
}
