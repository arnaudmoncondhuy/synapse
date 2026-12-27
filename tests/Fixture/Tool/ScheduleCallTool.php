<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

/**
 * Un outil à plusieurs champs, qui ne décrit pas lui-même ce qu'il fait.
 */
#[AsTool('schedule_call', 'Programme un appel.')]
#[ToolPermission(ToolPermission::ANYONE)]
final class ScheduleCallTool
{
    /**
     * @param array<mixed>            $tags
     * @param list<ScheduleCallPlace> $others
     */
    public function __invoke(string $message, bool $urgent = false, bool $copy = false, int $delay = 0, ?string $after = null, array $tags = [], string $note = '', ?ScheduleCallPlace $place = null, array $others = []): string
    {
        return 'Appel programmé : '.$message;
    }
}
