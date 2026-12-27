<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Les outils de l'application, sans celui qui exécute du code quand l'adresse du bac à sable est
 * vide : une même configuration sert ainsi là où il est posé et là où il ne l'est pas.
 */
final readonly class CodeSandboxToolbox implements ToolboxInterface
{
    public function __construct(
        private ToolboxInterface $inner,
        private CodeSandbox $sandbox,
    ) {
    }

    public function getTools(): array
    {
        $tools = $this->inner->getTools();

        return $this->sandbox->placed() ? $tools : array_values(array_filter($tools, static fn (Tool $tool): bool => CodeSandbox::TOOL !== $tool->getName()));
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        return $this->inner->execute($toolCall);
    }
}
