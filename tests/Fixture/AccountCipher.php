<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\ConversationCipher;

/**
 * Le chiffreur d'une application : une clé par compte, tirée d'une clé racine qu'un essai peut
 * changer ou abîmer.
 */
final class AccountCipher implements ConversationCipher
{
    public const string ROOT = 'la clé de l\'atelier';

    /** La clé racine en service ; vide, le chiffreur est en panne. */
    public static string $root = self::ROOT;

    public function encrypt(#[\SensitiveParameter] string $text, ?string $account): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return 'v1:'.base64_encode($nonce.sodium_crypto_secretbox($text, $nonce, self::key($account)));
    }

    public function decrypt(string $encrypted, ?string $account): string
    {
        $raw = (string) base64_decode(substr($encrypted, 3), true);
        $text = sodium_crypto_secretbox_open(substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::key($account));

        return false === $text ? throw new \RuntimeException('La clé ne va pas à '.$encrypted) : $text;
    }

    private static function key(?string $account): string
    {
        return '' === self::$root ? throw new \RuntimeException('Aucune clé.') : hash_hmac('sha256', $account ?? '', self::$root, true);
    }
}
