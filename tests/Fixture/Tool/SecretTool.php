<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('read_salaries', 'Lit les salaires.')]
#[ToolPermission('ROLE_ACCOUNTING')]
final class SecretTool
{
    public bool $called = false;

    public function __invoke(): string
    {
        $this->called = true;

        return 'Salaires.';
    }
}
