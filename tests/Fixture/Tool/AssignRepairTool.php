<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\Tests\Fixture\WorkshopSkills;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;

/**
 * Un outil dont les choix d'un champ viennent d'un service de l'application.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('assign_repair', 'Confie une réparation à un métier de l\'atelier.')]
final class AssignRepairTool
{
    public function __invoke(#[Schema(provider: WorkshopSkills::class)] string $skill): string
    {
        return 'Confiée à la '.$skill.'.';
    }
}
