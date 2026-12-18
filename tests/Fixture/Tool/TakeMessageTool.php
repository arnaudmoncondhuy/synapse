<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\Agent\EndsAnswer;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('take_message', 'Prend un message et termine l\'échange.')]
final class TakeMessageTool implements EndsAnswer
{
    public function __invoke(string $message): string
    {
        return 'Message pris : '.$message;
    }
}
