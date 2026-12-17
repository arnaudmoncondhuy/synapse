<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\SecretMask;

/**
 * Le titre d'un fil, tiré de ce que la personne y a dit en premier : sa première ligne, sans
 * secret, coupée entre deux mots.
 */
final class Title
{
    public const int LENGTH = 60;

    public static function from(string $said): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', strtok(SecretMask::hide(trim($said)), "\n") ?: ''));

        if (mb_strlen($line) <= self::LENGTH) {
            return $line;
        }

        $cut = mb_substr($line, 0, self::LENGTH);
        $space = mb_strrpos($cut, ' ');

        return rtrim(false === $space || $space < self::LENGTH / 2 ? $cut : mb_substr($cut, 0, $space), ' ,;:.').'…';
    }
}
