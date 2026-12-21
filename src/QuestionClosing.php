<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Comment une question laissée à la personne s'est fermée.
 */
enum QuestionClosing: string
{
    /** La personne y a répondu. */
    case Answered = 'answered';

    /** La personne l'a écartée sans répondre. */
    case Dismissed = 'dismissed';

    /** Celui qui l'a posée l'a retirée : elle n'avait plus lieu d'être. */
    case Withdrawn = 'withdrawn';

    /** Une autre a pris sa place. */
    case Replaced = 'replaced';

    /** Restée trop longtemps sans réponse. */
    case Expired = 'expired';
}
