<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * La boîte à outils qui dit en français au modèle qu'un outil a échoué, par {@see ToolFailure}, au
 * lieu de « An error occurred while executing tool ». Le détail de la panne va au journal de
 * l'application, jamais au modèle.
 *
 * @internal
 */
final readonly class ReadableFailuresToolbox implements ToolboxInterface
{
    public function __construct(
        private ToolboxInterface $tools,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function getTools(): array
    {
        return $this->tools->getTools();
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        try {
            return $this->tools->execute($toolCall);
        } catch (ToolExecutionExceptionInterface $failed) {
            $this->logger?->warning('L\'outil « {tool} » a échoué.', ['tool' => $toolCall->getName(), 'exception' => $failed->getPrevious() ?? $failed]);

            return new ToolResult($toolCall, ToolFailure::toldFor($toolCall->getName(), $failed));
        }
    }
}
