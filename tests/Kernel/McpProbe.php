<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Kernel;

use ArnaudMoncondhuy\Synapse\Bridge\Oauth\TokenAuthenticator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Tient la place du serveur MCP : il dit qui l'appelle, et avec quelles portées.
 */
final readonly class McpProbe
{
    public function __construct(private TokenStorageInterface $tokens)
    {
    }

    public function __invoke(): JsonResponse
    {
        $token = $this->tokens->getToken();

        return new JsonResponse(['account' => $token?->getUserIdentifier(), 'scopes' => $token?->getAttribute(TokenAuthenticator::SCOPES)]);
    }
}
