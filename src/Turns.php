<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Combien d'appels au modèle une tâche fait d'un passage : un seul, plusieurs avec leur maximum
 * (un réveil à deux étages), ou autant d'allers-retours que les réglages en permettent (une
 * discussion qui enchaîne les actions).
 */
final readonly class Turns
{
    /**
     * @param int|null    $max      le plus d'appels d'un passage ; nul, les allers-retours que les réglages permettent à la tâche
     * @param string|null $sentence ce que font ces tours, en peu de mots
     */
    public function __construct(
        public ?int $max = 1,
        public ?string $sentence = null,
    ) {
        if (null !== $max && $max < 1) {
            throw new \InvalidArgumentException('Une tâche fait au moins un appel.');
        }
    }

    public static function one(?string $sentence = null): self
    {
        return new self(1, $sentence);
    }

    public static function upTo(int $max, ?string $sentence = null): self
    {
        return new self($max, $sentence);
    }

    /**
     * Autant d'allers-retours que les réglages en permettent à la tâche (`rounds`).
     */
    public static function rounds(?string $sentence = null): self
    {
        return new self(null, $sentence);
    }
}
