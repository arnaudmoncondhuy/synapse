<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Oauth;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Les documents de découverte OAuth : c'est par eux qu'un client apprend où s'inscrire, où
 * demander l'accord et où échanger le code.
 *
 * Ils restent à la racine du domaine, sans extension, et publics (RFC 8414 §3, RFC 9728 §3).
 * La ressource protégée se publie sous deux chemins : nu, et suivi du chemin du serveur MCP
 * (RFC 9728 §3.1), que les clients récents interrogent.
 */
final readonly class MetadataController
{
    /**
     * @param list<string> $scopes   les portées qu'un jeton peut porter
     * @param string       $resource la route du serveur MCP
     */
    public function __construct(
        private UrlGeneratorInterface $urls,
        private array $scopes,
        private string $resource,
    ) {
    }

    public function authorizationServer(Request $request): JsonResponse
    {
        return new JsonResponse([
            'issuer' => $request->getSchemeAndHttpHost(),
            'authorization_endpoint' => $this->urls->generate('oauth2_authorize', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'token_endpoint' => $this->urls->generate('oauth2_token', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'registration_endpoint' => $this->urls->generate('synapse_oauth_register', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'response_types_supported' => ['code'],
            'grant_types_supported' => RegistrationController::GRANTS,
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic'],
            'scopes_supported' => $this->scopes,
        ]);
    }

    /**
     * L'adresse des métadonnées de la ressource, suivie du chemin du serveur MCP.
     */
    public static function resourceMetadata(UrlGeneratorInterface $urls, string $resource): string
    {
        $path = (string) parse_url($urls->generate($resource), \PHP_URL_PATH);

        return $urls->generate('synapse_oauth_resource', ['path' => '/' === $path ? '' : $path], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function protectedResource(Request $request): JsonResponse
    {
        return new JsonResponse([
            'resource' => $this->urls->generate($this->resource, [], UrlGeneratorInterface::ABSOLUTE_URL),
            'authorization_servers' => [$request->getSchemeAndHttpHost()],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => $this->scopes,
        ]);
    }
}
