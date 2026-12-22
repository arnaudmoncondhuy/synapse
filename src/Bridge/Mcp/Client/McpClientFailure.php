<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

/**
 * Un échange avec un serveur MCP distant qui n'a pas abouti : le serveur ne répond pas, refuse
 * l'accès, ou répond par une erreur du protocole. Son message va au journal, jamais au modèle ; pour
 * un serveur ajouté par une personne, dont l'adresse et les mots ne s'écrivent pas au journal, seule
 * y va sa sorte.
 *
 * @internal
 */
final class McpClientFailure extends \RuntimeException
{
    public const string UNREACHABLE = 'injoignable';

    public const string DENIED = 'connexion refusée';

    public const string FORBIDDEN = 'accès interdit';

    public const string PROTOCOL = 'réponse inattendue';

    public function __construct(
        string $message,
        public readonly string $kind = self::PROTOCOL,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
