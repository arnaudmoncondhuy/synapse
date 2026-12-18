<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Si une adresse de l'application mène quelque part : de quoi neutraliser un lien que le modèle a
 * inventé.
 */
interface LinkCheck
{
    /**
     * @param string $path le chemin de l'adresse, sans hôte ni paramètres
     */
    public function exists(string $path): bool;
}
