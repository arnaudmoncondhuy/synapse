<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Une boîte à outils réduite aux outils qu'un agent a nommés.
 *
 * Une classe peut déclarer plusieurs outils : la boîte d'origine les offrirait tous, alors
 * qu'un agent n'a droit qu'à ceux de sa liste. Un outil hors liste n'est ni montré ni exécuté.
 */
final readonly class NamedToolbox implements ToolboxInterface
{
    /**
     * @param list<string> $names
     */
    public function __construct(
        private ToolboxInterface $tools,
        private array $names,
    ) {
    }

    public function getTools(): array
    {
        return array_values(array_filter(
            $this->tools->getTools(),
            fn (Tool $tool): bool => \in_array($tool->getName(), $this->names, true),
        ));
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        if (!\in_array($toolCall->getName(), $this->names, true)) {
            throw ToolNotFoundException::notFoundForToolCall($toolCall);
        }

        return $this->tools->execute($toolCall);
    }
}
