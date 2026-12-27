<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\MissingProviderKey;

/**
 * Une plateforme qui dit, sans appeler son fournisseur, si ce que l'application lui donne peut servir.
 */
interface KeyedPlatform
{
    /**
     * Vérifie la clé, ou ce qui désigne le compte qui paie.
     *
     * @throws MissingProviderKey quand elle manque ou ne peut pas servir
     */
    public function checkKey(): void;
}
