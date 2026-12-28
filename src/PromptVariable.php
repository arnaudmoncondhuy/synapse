<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une variable d'une consigne : la place, écrite `{{ nom }}`, où l'application pose une valeur au
 * moment de l'appel.
 */
final readonly class PromptVariable
{
    /**
     * @param string $name    son nom entre les accolades : minuscules, chiffres et tirets bas
     * @param string $label   ce qu'elle porte, en quelques mots : « le prénom de la personne »
     * @param string $example une valeur d'essai, que l'aperçu de la page de suivi pose à sa place
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $example,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name)) {
            throw new \InvalidArgumentException(\sprintf('Une variable de consigne se nomme en minuscules, chiffres et tirets bas, une lettre d\'abord : « %s » ne convient pas.', $name));
        }

        if ('' === trim($label) || mb_strlen($label) > Brief::NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('La variable « %s » dit ce qu\'elle porte, en %d caractères au plus.', $name, Brief::NAME_LENGTH));
        }
    }
}
