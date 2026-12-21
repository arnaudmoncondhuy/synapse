<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

/**
 * Les usages d'une application qui cherche par le sens : ranger la mémoire, au niveau des
 * empreintes ; trier, au niveau rapide, qui n'en rend pas ; et une recherche qui nomme son propre
 * modèle.
 */
enum EmbeddingPurpose: string implements Purpose
{
    case Memory = 'memory';
    case Sorting = 'sorting';
    case Search = 'search';

    public function role(): Role
    {
        return match ($this) {
            self::Memory => Role::Embedding,
            self::Sorting, self::Search => Role::Light,
        };
    }
}
