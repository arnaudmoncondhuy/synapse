<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

/**
 * Ce qu'on a découvert de la connexion à un serveur MCP : qui la donne, et comment.
 *
 * @internal
 */
final readonly class OauthServer
{
    /**
     * @param string       $resource le nom du serveur MCP, joint à chaque demande : un jeton donné pour lui ne vaut pas ailleurs
     * @param list<string> $scopes   ce que la connexion demande
     * @param list<string> $methods  comment un client s'authentifie auprès du point de jeton
     * @param bool         $signs    vrai quand le retour de connexion nomme qui l'a donnée
     */
    public function __construct(
        public string $issuer,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public ?string $registrationEndpoint,
        public string $resource,
        public array $scopes,
        public array $methods,
        public bool $signs,
    ) {
    }
}
