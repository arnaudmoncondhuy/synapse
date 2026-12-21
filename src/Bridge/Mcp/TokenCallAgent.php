<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

use ArnaudMoncondhuy\Synapse\McpCallAgent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * L'agent d'une requête MCP d'après son jeton de sécurité : le client OAuth qui l'a obtenu
 * (posé sous {@see self::CLIENT} par le serveur OAuth du paquet), sinon la personne du jeton.
 */
final readonly class TokenCallAgent implements McpCallAgent
{
    public const string CLIENT = 'synapse_oauth_client';

    public function __construct(
        private ?TokenStorageInterface $tokens = null,
    ) {
    }

    public function agent(): ?string
    {
        $token = $this->tokens?->getToken();

        if (null === $token) {
            return null;
        }

        $client = $token->hasAttribute(self::CLIENT) ? $token->getAttribute(self::CLIENT) : null;
        $agent = \is_string($client) && '' !== $client ? $client : $token->getUserIdentifier();

        return '' === $agent ? null : mb_strcut($agent, 0, 190);
    }
}
