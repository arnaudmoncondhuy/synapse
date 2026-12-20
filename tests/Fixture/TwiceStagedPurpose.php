<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Stage;
use ArnaudMoncondhuy\Synapse\StagedPurpose;

/**
 * Un usage qui déclare deux fois le même étage.
 */
enum TwiceStagedPurpose: string implements StagedPurpose
{
    case Chat = 'chat';

    public function role(): Role
    {
        return Role::Light;
    }

    public function stages(): array
    {
        return [new Stage('quick'), new Stage('quick', Role::Strong)];
    }
}
