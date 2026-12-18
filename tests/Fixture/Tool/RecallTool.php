<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\Agent\NeedsFeature;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('recall', 'Relit les notes de la personne.')]
final class RecallTool implements NeedsFeature
{
    public static function feature(): Feature
    {
        return Feature::Memory;
    }

    public function __invoke(): string
    {
        return 'Notes relues';
    }
}
