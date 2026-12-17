<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

enum IntPurpose: int implements Purpose
{
    case First = 1;

    public function role(): Role
    {
        return Role::Light;
    }
}
