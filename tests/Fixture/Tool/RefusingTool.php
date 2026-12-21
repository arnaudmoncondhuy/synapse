<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\FromContext;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Mcp\Exception\ToolCallException;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('keep_fact', 'Retient un fait.')]
final class RefusingTool
{
    /** @var list<?string> */
    public array $accounts = [];

    public function __invoke(string $fact, #[FromContext(FromContext::ACCOUNT)] ?string $account = null): string
    {
        $this->accounts[] = $account;

        throw new ToolCallException('Cette clé ne fait que lire : elle ne retient aucun fait.');
    }
}
