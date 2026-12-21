<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\PresetPurpose;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Stage;
use ArnaudMoncondhuy\Synapse\StagedPurpose;

/**
 * Des tâches qui nomment un préréglage de l'application : le tri qui veut l'« économe », le réveil
 * dont un étage veut le « précis », la discussion qui garde le préréglage de départ.
 */
enum PresetTestPurpose: string implements PresetPurpose, StagedPurpose
{
    case Sorting = 'sorting';
    case Wake = 'wake';
    case Chat = 'chat';

    public function role(): Role
    {
        return Role::Standard;
    }

    public function preset(): ?string
    {
        return self::Sorting === $this ? 'econome' : null;
    }

    public function stages(): array
    {
        return self::Wake === $this ? [new Stage('triage', Role::Light), new Stage('thinking', Role::Strong, preset: 'precis')] : [];
    }
}
