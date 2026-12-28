<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * D'où vient le titre d'un fil. Seul un titre choisi ne se remplace jamais tout seul.
 */
enum TitleSource: string
{
    /** Le début du premier message, faute de mieux. */
    case Message = 'message';

    /** Un modèle l'a écrit, d'après les premiers échanges. */
    case Model = 'model';

    /** La personne ou l'application l'a choisi. */
    case Chosen = 'chosen';
}
