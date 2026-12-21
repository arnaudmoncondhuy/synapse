<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

/**
 * Un échange avec un serveur MCP distant qui n'a pas abouti : le serveur ne répond pas, refuse
 * l'accès, ou répond par une erreur du protocole. Son message va au journal, jamais au modèle.
 *
 * @internal
 */
final class McpClientFailure extends \RuntimeException
{
}
