<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\MissingProviderKey;

/**
 * Une plateforme dont l'application donne la clé au moment de l'appel.
 */
interface KeyedPlatform
{
    /**
     * Demande la clé et la vérifie, sans appeler le fournisseur.
     *
     * @throws MissingProviderKey quand elle manque ou ne peut pas servir
     */
    public function checkKey(): void;
}
