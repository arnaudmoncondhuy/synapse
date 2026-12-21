<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\SecretMask;

/**
 * Comment un texte devient des morceaux de la mémoire : les secrets masqués, les blancs réduits,
 * puis coupé en morceaux d'au plus {@see MAX} caractères, aux paragraphes, puis aux phrases, puis
 * n'importe où pour un bloc sans fin. Un morceau tient sous la limite d'un modèle d'empreintes
 * (8 192 tokens), sans mélanger trop de choses pour être bien retrouvé.
 */
final class ChunkText
{
    /** Environ 1 500 tokens. */
    public const int MAX = 6000;

    private function __construct()
    {
    }

    /** Le texte tel qu'il peut entrer dans la mémoire : secrets masqués, blancs réduits. */
    public static function safe(string $text): string
    {
        $text = SecretMask::hide(str_replace(["\r\n", "\r"], "\n", $text));
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace('/\s*\n\s*\n\s*/u', "\n\n", $text);

        return trim((string) preg_replace('/ ?\n ?/u', "\n", $text));
    }

    /**
     * Le texte coupé en morceaux ; aucun morceau n'est vide.
     *
     * @return list<string>
     */
    public static function parts(string $text, int $max = self::MAX): array
    {
        $text = trim($text);

        if (mb_strlen($text) <= $max) {
            return '' === $text ? [] : [$text];
        }

        $parts = [];
        $current = '';

        foreach (preg_split('/\n\s*\n|(?<=[.!?])\s+/u', $text) ?: [$text] as $piece) {
            $piece = trim($piece);

            while (mb_strlen($piece) > $max) {
                if ('' !== $current) {
                    $parts[] = $current;
                    $current = '';
                }

                $parts[] = mb_substr($piece, 0, $max);
                $piece = trim(mb_substr($piece, $max));
            }

            if ('' === $piece) {
                continue;
            }

            if ('' !== $current && mb_strlen($current) + mb_strlen($piece) + 1 > $max) {
                $parts[] = $current;
                $current = $piece;
            } else {
                $current = '' === $current ? $piece : $current."\n".$piece;
            }
        }

        if ('' !== $current) {
            $parts[] = $current;
        }

        return $parts;
    }
}
