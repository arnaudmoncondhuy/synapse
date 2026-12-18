<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\ToolStep;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('look_up', 'Cherche une fiche par son nom.')]
#[ToolStep('Je regarde la fiche')]
final class LookUpTool
{
    /** @var list<string> */
    public array $asked = [];

    public function __invoke(string $name): string
    {
        $this->asked[] = $name;

        return 'Fiche de '.$name;
    }
}
