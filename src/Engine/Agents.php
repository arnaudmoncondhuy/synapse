<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\UnknownAgent;
use Psr\Container\ContainerInterface;

/**
 * Les agents déclarés par l'application, par leur nom.
 */
final readonly class Agents
{
    public function __construct(
        private ContainerInterface $definitions,
    ) {
    }

    public function has(string $name): bool
    {
        return $this->definitions->has($name);
    }

    /**
     * @throws UnknownAgent quand aucun agent ne porte ce nom
     */
    public function get(string $name): AgentDefinition
    {
        if (!$this->definitions->has($name)) {
            throw UnknownAgent::of($name);
        }

        $definition = $this->definitions->get($name);
        \assert($definition instanceof AgentDefinition);

        return $definition;
    }
}
