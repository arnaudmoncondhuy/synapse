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

    /** Les lettres qu'aucune décomposition ne ramène à une lettre simple. */
    private const array LETTERS = [
        'æ' => 'ae', 'œ' => 'oe', 'ß' => 'ss', 'ø' => 'o', 'đ' => 'd', 'ð' => 'd', 'ħ' => 'h', 'ı' => 'i',
        'ł' => 'l', 'ŧ' => 't', 'þ' => 'th',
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
        $word = mb_strtolower($word, 'UTF-8');
        $apart = \Normalizer::normalize($word, \Normalizer::FORM_D);

        return strtr((string) preg_replace('/\p{Mn}+/u', '', false === $apart ? $word : $apart), self::LETTERS);
    }
}
