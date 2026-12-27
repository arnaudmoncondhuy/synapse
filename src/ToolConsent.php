<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Comment une personne autorise un outil de l'assistant.
 *
 * Les libellés reprennent ceux de l'écran des connecteurs de Claude ; les valeurs gardées
 * (`forbidden`, `ask`, `always`) ne changent pas.
 *
 * Ce choix ne lève pas la règle du texte venu du dehors : après lui, un outil qui n'est pas en
 * lecture seule attend l'accord, même réglé sur « Toujours autoriser », tant que les réglages ne
 * coupent pas cette règle ({@see Protection::OutsideApproval}).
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
            self::Forbidden => 'Bloqué',
            self::Ask => 'Toujours demander',
            self::Always => 'Toujours autoriser',
        };
    }

    /**
     * Ce que le choix veut dire, en une phrase adressée à la personne.
     *
     * @param string $assistant le nom de l'assistant tel que l'application le donne (« Nestor »)
     */
    public function explain(string $assistant): string
    {
        $assistant = '' === trim($assistant) ? 'L\'assistant' : trim($assistant);

        return match ($this) {
            self::Forbidden => $assistant.' ne peut pas utiliser cet outil.',
            self::Ask => $assistant.' demande ton accord avant chaque utilisation.',
            self::Always => $assistant.' s\'en sert sans demander à chaque fois.',
        };
    }
}
