<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui ouvre un serveur MCP distant, déclaré sous `synapse.mcp_clients` : l'application garde
 * ses secrets et donne, à chaque échange, les en-têtes qui l'authentifient — un jeton porteur, une
 * clé. Le paquet ne garde aucun de ces en-têtes ailleurs qu'en mémoire, le temps de l'échange, et
 * ne les écrit jamais au journal.
 *
 * Une application en déclare un service sous le nom de cette interface, ou le nomme sous
 * `synapse.mcp_credentials`. Sans lui, les serveurs sont appelés sans en-tête.
 */
interface McpServerCredentials
{
    /**
     * @param string      $server  le nom du serveur, tel que l'application le déclare
     * @param string|null $account le compte au nom duquel la réponse travaille ; nul hors d'une réponse
     *
     * @return array<string, string>|null les en-têtes à joindre, par leur nom ; nul quand ce compte
     *                                    n'a pas accès à ce serveur : ses outils ne lui sont pas montrés
     */
    public function headers(string $server, ?string $account): ?array;
}
