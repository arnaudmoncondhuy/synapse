<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\ConversationCipher;

/**
 * Le chiffreur de la démonstration, avec `DEMO_CIPHER=1` : une clé par compte, tirée d'une phrase.
 * `DEMO_CIPHER` à une autre valeur change la phrase, et rend illisible ce qui a été écrit avant.
 */
final readonly class DemoCipher implements ConversationCipher
{
    public function encrypt(#[\SensitiveParameter] string $text, ?string $account): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($text, $nonce, self::key($account)));
    }

    public function decrypt(string $encrypted, ?string $account): ?string
    {
        $raw = (string) base64_decode($encrypted, true);
        $text = sodium_crypto_secretbox_open(substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::key($account));

        return false === $text ? null : $text;
    }

    private static function key(?string $account): string
    {
        return hash_hmac('sha256', $account ?? '', 'l\'atelier du pont '.getenv('DEMO_CIPHER'), true);
    }
}
