<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\SecretMask;

/**
 * Le titre d'un fil, tiré de ce que la personne y a dit en premier : sa première ligne, sans
 * secret ni signe invisible, coupée entre deux mots.
 */
final class Title
{
    public const int LENGTH = 60;

    /**
     * Le titre que ce message donne à un fil qui n'en a pas.
     *
     * @param array<string, mixed> $content
     */
    public static function of(MessageRole $role, array $content): string
    {
        return self::from(self::said($role, $content));
    }

    /**
     * Ce que dit un message : son texte, ou ce qu'on y a entendu quand il n'en a pas.
     *
     * @param array<string, mixed> $content
     */
    public static function said(MessageRole $role, array $content): string
    {
        $readable = MessageCodec::readable($role, $content);

        return '' === trim($readable) ? MessageCodec::heard($role, $content) : $readable;
    }

    public static function from(string $said): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', strtok(SecretMask::hide(trim(Fence::undisguised($said))), "\n") ?: ''));

        if (mb_strlen($line) <= self::LENGTH) {
            return $line;
        }

        $cut = mb_substr($line, 0, self::LENGTH);
        $space = mb_strrpos($cut, ' ');

        return rtrim(false === $space || $space < self::LENGTH / 2 ? $cut : mb_substr($cut, 0, $space), ' ,;:.').'…';
    }
}
