<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\SynapseBundle;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Une boîte du serveur MCP dont la liste d'outils ne se lit pas.
 */
#[AutoconfigureTag(SynapseBundle::MCP_TOOLBOX_TAG)]
final readonly class DownMcpToolbox implements ToolboxInterface
{
    public function getTools(): array
    {
        throw new \RuntimeException('La liste des outils ne se lit pas.');
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        throw new \RuntimeException('Aucun outil ne sert.');
    }
}
