<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où les données d'un usage ont le droit d'être traitées.
 *
 * Une région se juge par son nom : « eu » et les régions « europe-… » sont en Europe ; « global »,
 * « us », toute autre région et une région inconnue n'y sont pas.
 */
enum DataZone: string
{
    /** Les données restent en Europe. */
    case Europe = 'eu';

    /** Les données peuvent être traitées n'importe où. */
    case Anywhere = 'any';

    public function allows(?string $region): bool
    {
        return self::Anywhere === $this || self::inEurope($region);
    }

    public static function inEurope(?string $region): bool
    {
        if (null === $region) {
            return false;
        }

        $region = strtolower($region);

        return 'eu' === $region || str_starts_with($region, 'europe-');
    }
}
