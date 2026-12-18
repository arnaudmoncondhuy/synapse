<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

enum DemoPurpose: string implements Purpose
{
    case Chat = 'assistant.chat';

    public function role(): Role
    {
        return Role::Standard;
    }
}
