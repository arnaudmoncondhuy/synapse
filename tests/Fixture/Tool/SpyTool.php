<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('spy', 'Regarde la réponse en cours.')]
final class SpyTool
{
    public ?string $seenRun = null;

    public function __construct(private readonly RunScope $scope)
    {
    }

    public function __invoke(): string
    {
        $this->seenRun = $this->scope->context()?->run;

        return 'vu';
    }
}
