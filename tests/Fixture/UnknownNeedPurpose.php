<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\Role;

/**
 * Un usage qui demande une compétence que le catalogue ne connaît pas.
 */
enum UnknownNeedPurpose: string implements NeedsAbilities
{
    case Smell = 'smell';

    public function role(): Role
    {
        return Role::Light;
    }

    public function needs(): array
    {
        return ['odorat'];
    }
}
