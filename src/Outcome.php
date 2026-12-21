<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Comment un appel s'est terminé, et donc s'il se paie.
 */
enum Outcome: string
{
    /** Le modèle a répondu, et la réponse a été lue. Payé. */
    case Answered = 'answered';

    /** Le modèle a répondu, mais la réponse n'a pas pu être lue. Payé quand même. */
    case Unreadable = 'unreadable';

    /**
     * La réponse en flux s'est arrêtée avant sa fin, payée pour ce qui a été relevé ; ou l'appel,
     * parti, a été coupé par le délai d'attente, compté à son coût estimé.
     */
    case Interrupted = 'interrupted';

    /** Le fournisseur a renvoyé une erreur. Non payé. */
    case Failed = 'failed';

    /** Un plafond a empêché l'appel de partir. Non payé. */
    case Refused = 'refused';

    public function isBilled(): bool
    {
        return match ($this) {
            self::Answered, self::Unreadable, self::Interrupted => true,
            self::Failed, self::Refused => false,
        };
    }
}
