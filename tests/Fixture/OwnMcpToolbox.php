<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\SynapseBundle;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\UndeclaredTool;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Une boîte que l'application ne sert qu'à son serveur MCP : un outil à elle, et un que
 * l'assistant a déjà.
 */
#[AutoconfigureTag(SynapseBundle::MCP_TOOLBOX_TAG)]
final readonly class OwnMcpToolbox implements ToolboxInterface
{
    private Toolbox $tools;

    public function __construct()
    {
        $this->tools = new Toolbox([new UndeclaredTool(), new LookUpTool()]);
    }

    public function getTools(): array
    {
        return $this->tools->getTools();
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        return $this->tools->execute($toolCall);
    }
}
