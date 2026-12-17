<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que la personne lit pendant que l'outil travaille, en quelques mots et à la première
 * personne : « Je regarde l'agenda ». Un outil qui n'en déclare pas montre l'étape commune.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class ToolStep
{
    public function __construct(
        public string $label,
    ) {
        if ('' === trim($label) || mb_strlen($label) > 80) {
            throw new \InvalidArgumentException('L\'étape d\'un outil doit compter de 1 à 80 caractères.');
        }
    }
}
