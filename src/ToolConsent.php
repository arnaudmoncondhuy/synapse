<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Comment une personne autorise un outil de l'assistant.
 *
 * Ce choix ne lève jamais la règle du texte venu du dehors : après lui, un outil qui n'est pas en
 * lecture seule attend l'accord, même réglé sur « toujours ».
 */
enum ToolConsent: string
{
    /** Jamais offert au modèle, jamais exécuté. */
    case Forbidden = 'forbidden';

    /** Attend l'accord de la personne à chaque appel. */
    case Ask = 'ask';

    /** Se fait sans demander. */
    case Always = 'always';

    public function label(): string
    {
        return match ($this) {
            self::Forbidden => 'Interdit',
            self::Ask => 'Sur demande',
            self::Always => 'Tout le temps',
        };
    }
}
