<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\MissingProviderKey;
use ArnaudMoncondhuy\Synapse\ProviderKeys;

/**
 * Demande une clé à l'application, sans rien laisser passer de ce que son erreur dirait.
 *
 * @internal
 */
final class KeyReading
{
    /**
     * @return non-empty-string la clé, sans les blancs qui l'entourent
     *
     * @throws MissingProviderKey
     */
    public static function of(ProviderKeys $keys, string $platform): string
    {
        $error = null;
        $key = null;

        try {
            $key = $keys->key($platform);
        } catch (\Throwable $failure) {
            $error = $failure::class;
        }

        if (null !== $error) {
            throw MissingProviderKey::unread($platform, $error);
        }

        $key = trim($key ?? '');

        return '' === $key ? throw MissingProviderKey::none($platform) : $key;
    }
}
