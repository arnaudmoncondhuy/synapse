<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Feature;

/**
 * Un outil qui appartient à une fonction qui se coupe : coupée pour la personne, il n'est ni
 * montré au modèle, ni exécuté.
 */
interface NeedsFeature
{
    public static function feature(): Feature;
}
