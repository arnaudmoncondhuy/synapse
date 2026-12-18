<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le relevé des appels reçus par le serveur MCP.
 */
interface McpCalls
{
    public function add(McpCall $call): void;

    /**
     * Les appels, du plus récent au plus ancien.
     *
     * @return list<McpCall>
     */
    public function latest(int $limit = 50): array;
}
