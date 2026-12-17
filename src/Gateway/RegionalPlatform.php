<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\PlatformInterface;

/**
 * Une plateforme qui sert chaque modèle depuis la région que ses réglages disent : la région
 * cesse d'être fixée une fois pour toutes dans la configuration de l'application.
 */
interface RegionalPlatform
{
    /**
     * @param non-empty-string $region « eu », « global », « europe-west4 »…
     */
    public function in(string $region): PlatformInterface;
}
