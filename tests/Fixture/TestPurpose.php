<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

enum TestPurpose: string implements Purpose
{
    case Sorting = 'sorting';
    case Chat = 'chat';
    case Research = 'research';

    public function role(): Role
    {
        return match ($this) {
            self::Sorting => Role::Light,
            self::Chat => Role::Standard,
            self::Research => Role::Strong,
        };
    }
}
