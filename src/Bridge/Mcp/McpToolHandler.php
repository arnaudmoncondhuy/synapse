<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

use ArnaudMoncondhuy\Synapse\ToolAccess;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Handler\ToolHandlerInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Un outil servi au serveur MCP : le droit de la personne se vérifie à chaque appel, puis l'outil
 * s'exécute comme pour l'assistant.
 *
 * @internal
 */
final readonly class McpToolHandler implements ToolHandlerInterface
{
    public const string REFUSED = 'Vous n\'avez pas le droit d\'utiliser cet outil.';

    public function __construct(
        private ToolboxInterface $tools,
        private ToolAccess $access,
        private string $name,
        private string $class,
    ) {
    }

    public function execute(array $arguments, ClientGateway $gateway): mixed
    {
        if (!$this->access->allows($this->name, $this->class)) {
            throw new ToolCallException(self::REFUSED);
        }

        try {
            return $this->tools->execute(new ToolCall('mcp', $this->name, $arguments))->getResult();
        } catch (ToolExecutionExceptionInterface $failure) {
            $message = $failure->getToolCallResult();

            throw new ToolCallException(\is_string($message) ? $message : 'L\'outil a échoué.', previous: $failure);
        }
    }
}
