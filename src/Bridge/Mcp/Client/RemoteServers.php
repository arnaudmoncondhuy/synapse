<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

/**
 * Des serveurs MCP distants qui dépendent de la personne, et ce qui les ouvre.
 *
 * @internal
 */
interface RemoteServers
{
    /**
     * Les serveurs de ce compte ; aucun sans compte.
     *
     * @return list<RemoteServer>
     */
    public function of(?string $account): array;

    /**
     * Les en-têtes qui ouvrent ce serveur pour ce compte ; nul quand il ne lui est pas ouvert.
     *
     * @return array<string, string>|null
     */
    public function headers(RemoteServer $server, ?string $account): ?array;

    /**
     * D'autres en-têtes, quand le serveur vient de refuser ceux-ci ; nul quand il n'y en a pas.
     *
     * @param array<string, string> $refused
     *
     * @return array<string, string>|null
     */
    public function renewed(RemoteServer $server, ?string $account, #[\SensitiveParameter] array $refused): ?array;
}
