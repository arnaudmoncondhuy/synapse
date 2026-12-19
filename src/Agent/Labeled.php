<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Un outil qui a un nom lisible, celui que la personne voit à l'écran à la place du nom
 * technique que le modèle appelle.
 */
interface Labeled
{
    public static function label(): string;
}
