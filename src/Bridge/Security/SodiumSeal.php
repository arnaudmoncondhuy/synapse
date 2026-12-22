<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Security;

use ArnaudMoncondhuy\Synapse\SecretSeal;

/**
 * Le sceau du paquet : un chiffrement authentifié (extension sodium), avec une clé tirée du secret
 * de l'application. Changer ce secret ferme tout ce qu'il a scellé.
 */
final readonly class SodiumSeal implements SecretSeal
{
    private const string PURPOSE = 'synapse-secret-seal';

    public function __construct(
        #[\SensitiveParameter]
        private string $secret,
    ) {
    }

    public function seal(#[\SensitiveParameter] string $secret): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($secret, $nonce, $this->key()));
    }

    public function open(string $sealed): ?string
    {
        $raw = base64_decode($sealed, true);

        if (false === $raw || \strlen($raw) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }

        $opened = sodium_crypto_secretbox_open(substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key());

        return false === $opened ? null : $opened;
    }

    private function key(): string
    {
        if ('' === $this->secret) {
            throw new \LogicException('Un secret ne se scelle pas sans le secret de l\'application (kernel.secret).');
        }

        return sodium_crypto_generichash(self::PURPOSE, sodium_crypto_generichash($this->secret), \SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
