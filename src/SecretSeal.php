<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Chiffre un secret avant qu'il se garde en base, pour que la base seule, copiée ou sauvegardée,
 * ne l'ouvre pas. Le paquet en fournit un, tiré du secret de l'application ; celle qui a déjà le
 * sien le nomme sous `synapse.added_servers.seal`, ou le déclare sous le nom de cette interface.
 */
interface SecretSeal
{
    public function seal(#[\SensitiveParameter] string $secret): string;

    /**
     * Le secret d'origine, ou nul quand il ne s'ouvre pas : la clé de l'application a changé, ou le
     * texte n'est pas entier.
     */
    public function open(string $sealed): ?string;
}
