<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Qui a fixé chaque champ d'une fiche de l'application, et ce que l'assistant a le droit d'y
 * écrire : jamais ce que la personne ou un service relié a fixé, même vide ; seulement un champ
 * qu'il a fixé lui-même, ou un champ vide que personne n'a fixé. La personne et un service relié
 * écrivent toujours. La carte se garde chez l'application, avec la fiche ({@see self::toArray()}).
 */
final readonly class FieldOrigins
{
    /**
     * @param array<string, SetBy> $origins
     */
    private function __construct(
        private array $origins,
    ) {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @param array<array-key, mixed> $stored la carte gardée, par nom de champ : « human », « ai » ou
     *                                        « connector » ; ce qui ne se lit pas est ignoré
     */
    public static function fromArray(array $stored): self
    {
        $origins = [];

        foreach ($stored as $field => $by) {
            $origin = \is_string($by) ? SetBy::tryFrom($by) : ($by instanceof SetBy ? $by : null);

            if (null !== $origin && '' !== (string) $field) {
                $origins[(string) $field] = $origin;
            }
        }

        return new self($origins);
    }

    /**
     * @return array<string, string> la carte à garder, par nom de champ
     */
    public function toArray(): array
    {
        return array_map(static fn (SetBy $by): string => $by->value, $this->origins);
    }

    public function of(string $field): ?SetBy
    {
        return $this->origins[$field] ?? null;
    }

    /**
     * La carte où ce champ a été fixé par `$by` ; nul l'oublie, comme pour un champ remis à zéro.
     */
    public function with(string $field, ?SetBy $by): self
    {
        $origins = $this->origins;

        if (null === $by) {
            unset($origins[$field]);
        } else {
            $origins[$field] = $by;
        }

        return new self($origins);
    }

    /**
     * Si `$by` peut écrire ce champ.
     *
     * @param bool $empty vrai quand le champ n'a pas de valeur
     */
    public function mayWrite(string $field, SetBy $by, bool $empty = false): bool
    {
        if (SetBy::Assistant !== $by) {
            return true;
        }

        $origin = $this->of($field);

        return SetBy::Assistant === $origin || (null === $origin && $empty);
    }
}
