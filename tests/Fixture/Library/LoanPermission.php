<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Library;

use ArnaudMoncondhuy\Authorization\Permission;

enum LoanPermission: string implements Permission
{
    case Lend = 'loan.lend';

    public function id(): string
    {
        return $this->value;
    }
}
