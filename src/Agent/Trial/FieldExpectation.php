<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Trial;

/**
 * Ce qu'un champ rendu par un appel à format fixe doit valoir : une valeur, des mots qu'il porte
 * ou ne porte pas, une borne (une date ou un nombre), ou rien.
 */
final readonly class FieldExpectation
{
    /**
     * @param list<string> $contains les mots qu'il porte, sans égard aux majuscules
     * @param list<string> $absent   les mots qu'il ne porte pas
     * @param string|null  $atMost   la plus grande valeur admise : une date (« 2026-12-25 », « +3 days ») ou un nombre
     * @param string|null  $atLeast  la plus petite
     * @param bool|null    $empty    vrai : le champ est vide ou absent ; faux : il a une valeur
     */
    public function __construct(
        public string $field,
        public mixed $equals = null,
        public array $contains = [],
        public array $absent = [],
        public ?string $atMost = null,
        public ?string $atLeast = null,
        public ?bool $empty = null,
    ) {
    }

    /**
     * Ce qui s'écarte de l'attendu dans ce champ.
     *
     * @param array<string, mixed> $fields
     *
     * @return list<string>
     */
    public function gaps(array $fields, \DateTimeImmutable $now): array
    {
        $value = $fields[$this->field] ?? null;
        $text = self::text($value);
        $label = \sprintf('« %s »', $this->field);
        $gaps = [];

        if (true === $this->empty && '' !== $text) {
            $gaps[] = \sprintf('%s n\'est pas vide : %s', $label, $text);
        }

        if (false === $this->empty && '' === $text) {
            $gaps[] = \sprintf('%s est vide', $label);
        }

        if (null !== $this->equals && mb_strtolower(self::text($this->equals)) !== mb_strtolower($text)) {
            $gaps[] = \sprintf('%s vaut « %s », pas « %s »', $label, $text, self::text($this->equals));
        }

        foreach ($this->contains as $word) {
            if (!str_contains(mb_strtolower($text), mb_strtolower($word))) {
                $gaps[] = \sprintf('%s ne dit pas « %s »', $label, $word);
            }
        }

        foreach ($this->absent as $word) {
            if (str_contains(mb_strtolower($text), mb_strtolower($word))) {
                $gaps[] = \sprintf('%s dit « %s »', $label, $word);
            }
        }

        foreach ([[$this->atMost, 1, 'après'], [$this->atLeast, -1, 'avant']] as [$bound, $sign, $word]) {
            if (null === $bound) {
                continue;
            }

            $compared = self::compare($text, $bound, $now);

            if (null === $compared) {
                $gaps[] = \sprintf('%s (« %s ») ne se compare pas à « %s »', $label, $text, $bound);
            } elseif ($sign === $compared) {
                $gaps[] = \sprintf('%s (« %s ») tombe %s « %s »', $label, $text, $word, $bound);
            }
        }

        return $gaps;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            null === $value => '',
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value) => trim((string) $value),
            default => (string) json_encode($value, \JSON_UNESCAPED_UNICODE),
        };
    }

    /**
     * -1, 0 ou 1 selon que la valeur est plus petite, égale ou plus grande que la borne ; nul quand
     * elles ne se comparent pas.
     */
    private static function compare(string $value, string $bound, \DateTimeImmutable $now): ?int
    {
        if ('' === $value) {
            return null;
        }

        if (is_numeric($value) && is_numeric($bound)) {
            return (float) $value <=> (float) $bound;
        }

        try {
            $date = new \DateTimeImmutable($value, $now->getTimezone());
            $limit = $now->modify($bound);
        } catch (\Throwable) {
            return null;
        }

        return $date->format('Y-m-d') <=> $limit->format('Y-m-d');
    }
}
