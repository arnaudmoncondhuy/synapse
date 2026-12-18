<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Helper;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Les outils de l'application, où l'outil qui confie une sous-tâche dit au modèle quels aides
 * existent et ce que chacun sait faire.
 */
final readonly class HelpersToolbox implements ToolboxInterface
{
    /**
     * @param iterable<Helper> $helpers
     * @param string           $tool    le nom de l'outil qui confie
     */
    public function __construct(
        private ToolboxInterface $inner,
        private iterable $helpers,
        private string $tool,
    ) {
    }

    public function getTools(): array
    {
        $list = [];

        foreach ($this->helpers as $helper) {
            $list[] = '- '.$helper->name().' : '.$helper->description();
        }

        return array_map(fn (Tool $tool): Tool => $tool->getName() === $this->tool
            ? new Tool($tool->getReference(), $tool->getName(), $tool->getDescription()."\nLes aides :\n".implode("\n", $list), $tool->getParameters(), $tool->getMetadata())
            : $tool, $this->inner->getTools());
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        return $this->inner->execute($toolCall);
    }
}
