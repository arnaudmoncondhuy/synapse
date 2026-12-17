<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

enum DrawingPurpose: string implements Purpose
{
    case Chat = 'chat';
    case Drawing = 'drawing';

    public function role(): Role
    {
        return match ($this) {
            self::Chat => Role::Standard,
            self::Drawing => Role::Image,
        };
    }
}
