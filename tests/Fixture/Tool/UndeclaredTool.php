<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('undeclared', 'Un outil qui ne dit pas qui peut s\'en servir.')]
final class UndeclaredTool
{
    public function __invoke(): string
    {
        return 'Fait.';
    }
}
