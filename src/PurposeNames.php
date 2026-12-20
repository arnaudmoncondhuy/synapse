<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le nom sous lequel un usage du journal se lit.
 *
 * Un usage que l'application déclare et nomme (`LabelledPurpose`) se lit sous son nom ; tout autre,
 * y compris un usage du journal que l'application ne déclare plus, se lit par sa valeur, ses points
 * changés en « · » : « learning · atelier » pour `learning.atelier`.
 */
final readonly class PurposeNames
{
    /**
     * @param class-string<Purpose>|null $purposes l'énumération des usages de l'application
     */
    public function __construct(private ?string $purposes = null)
    {
    }

    /**
     * Le nom lisible de l'usage, ou sa valeur rendue lisible quand l'application ne lui en donne pas.
     */
    public function name(string $value): string
    {
        return $this->label($value) ?? str_replace('.', ' · ', $value);
    }

    /**
     * Le nom lisible d'un étage de cet usage, ou son nom stable quand l'application ne le déclare
     * pas, ou plus.
     */
    public function stage(string $value, string $stage): string
    {
        if (null !== $this->purposes && is_subclass_of($this->purposes, StagedPurpose::class)) {
            try {
                $purpose = $this->purposes::tryFrom($value);
            } catch (\TypeError) {
                $purpose = null;
            }

            foreach (null === $purpose ? [] : Stage::of($purpose) as $declared) {
                if ($declared->name === $stage) {
                    return $declared->title();
                }
            }
        }

        return $stage;
    }

    /**
     * Le nom que l'application donne à cet usage, ou nul quand elle ne lui en donne pas.
     */
    public function label(string $value): ?string
    {
        if (null === $this->purposes || !is_subclass_of($this->purposes, LabelledPurpose::class)) {
            return null;
        }

        try {
            $purpose = $this->purposes::tryFrom($value);
        } catch (\TypeError) {
            return null;
        }

        $label = $purpose instanceof LabelledPurpose ? trim($purpose->label()) : '';

        return '' === $label ? null : $label;
    }
}
