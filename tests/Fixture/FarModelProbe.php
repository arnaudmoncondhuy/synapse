<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\ModelProbe;

/** L'essai d'un modèle demandé à un autre programme : le premier répond, les autres non. */
final class FarModelProbe implements ModelProbe
{
    public function probe(string $model): ?string
    {
        return 'scripted-light' === $model ? null : 'la clé manque là-bas';
    }
}
