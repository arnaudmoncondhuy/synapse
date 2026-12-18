<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une piste proposée dans une discussion qui n'a pas commencé : ce qu'elle propose, et le message
 * qui part quand la personne la choisit.
 */
final readonly class ChatOpening
{
    /**
     * @param string $label   ce que la piste propose, en quelques mots
     * @param string $message le message envoyé à sa place, écrit comme si la personne l'avait tapé
     */
    public function __construct(
        public string $label,
        public string $message,
    ) {
    }
}
