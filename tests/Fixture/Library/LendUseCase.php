<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Library;

use ArnaudMoncondhuy\Authorization\RequiresPermission;
use ArnaudMoncondhuy\Authorization\UseCase;

/**
 * Un cas d'usage comme en écrit une application : il porte son droit.
 */
#[RequiresPermission(LoanPermission::Lend)]
final class LendUseCase implements UseCase
{
    public function __invoke(string $title): string
    {
        return $title;
    }
}
