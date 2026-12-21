<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que fait l'application quand un agent connu appelle le serveur MCP d'une adresse nouvelle :
 * prévenir le développeur, par exemple. Le premier passage d'un agent n'alerte pas.
 */
interface McpAgentAlerts
{
    /**
     * @param list<McpAgentAddress> $known les adresses que l'agent avait déjà, de la plus récente à la plus ancienne
     */
    public function newAddress(McpAgentAddress $seen, array $known): void;
}
