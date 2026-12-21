<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les mots d'une recherche dans la mémoire, réduits à des lettres et des chiffres, en minuscules :
 * ce qui reste se cherche sans danger dans la recherche plein texte.
 */
final class MemoryWords
{
    /** Combien de mots de la recherche comptent au plus. */
    public const int MAX = 12;

    private const array ACCENTS = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o', 'œ' => 'oe',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss',
    ];

    private function __construct()
    {
    }

    /**
     * Les mots d'une recherche, sans doublon, de deux lettres au moins, douze au plus.
     *
     * @return list<string>
     */
    public static function of(string $query): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query, 'UTF-8'), -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return \array_slice(array_values(array_unique(array_filter($words, static fn (string $word): bool => mb_strlen($word) >= 2))), 0, self::MAX);
    }

    /**
     * Un mot sans accents ni majuscules, pour comparer deux mots sans tenir compte des accents.
     */
    public static function fold(string $word): string
    {
        return strtr(mb_strtolower($word, 'UTF-8'), self::ACCENTS);
    }
}
