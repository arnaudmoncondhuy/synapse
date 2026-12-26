<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\ProviderKeys;

/**
 * Les clés d'une application, qu'un essai change comme une personne le ferait à l'écran.
 */
final class StoredKeys implements ProviderKeys
{
    /** @var array<string, ?string> */
    public static array $keys = [];

    /** @var list<string> les plateformes dont la clé a été demandée, dans l'ordre */
    public static array $asked = [];

    /** Si le rangement est en panne : son erreur porte la clé. */
    public static bool $broken = false;

    /**
     * @param array<string, ?string> $keys
     */
    public static function hold(array $keys, bool $broken = false): void
    {
        self::$keys = $keys;
        self::$asked = [];
        self::$broken = $broken;
    }

    public function key(string $platform): ?string
    {
        self::$asked[] = $platform;
        $key = self::$keys[$platform] ?? null;

        return self::$broken ? throw new \DomainException('Illisible : '.$key) : $key;
    }
}
