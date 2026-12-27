<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\Protections;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Les outils de l'application, où l'outil de recherche dit au modèle les mots qu'une recherche peut
 * porter d'après les réglages ({@see Protection::PrivateSearch}).
 */
final readonly class SearchWordingToolbox implements ToolboxInterface
{
    public function __construct(
        private ToolboxInterface $inner,
        private Protections $protections,
    ) {
    }

    public function getTools(): array
    {
        $tools = $this->inner->getTools();

        if ($this->protections->active(Protection::PrivateSearch)) {
            return $tools;
        }

        return array_map(static fn (Tool $tool): Tool => WebResearch::TOOL === $tool->getName()
            ? new Tool($tool->getReference(), $tool->getName(), str_replace(WebResearch::PUBLIC_WORDS, WebResearch::PRIVATE_WORDS, $tool->getDescription()), $tool->getParameters(), $tool->getMetadata())
            : $tool, $tools);
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        return $this->inner->execute($toolCall);
    }
}
