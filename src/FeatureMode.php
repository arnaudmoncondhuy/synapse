<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le réglage d'une fonction, pour toute l'application.
 */
enum FeatureMode: string
{
    case Off = 'off';
    case On = 'on';
    case Choice = 'choice';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Désactivée',
            self::On => 'Toujours activée',
            self::Choice => 'Au choix de chaque personne',
        };
    }
}
