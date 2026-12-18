<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Oauth;

use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\ValueObject\Grant;
use League\Bundle\OAuth2ServerBundle\ValueObject\RedirectUri;
use League\Bundle\OAuth2ServerBundle\ValueObject\Scope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * L'inscription d'un client par lui-même (RFC 7591), qui permet de ne coller que l'adresse du
 * serveur dans le connecteur.
 *
 * S'inscrire ne donne accès à rien : le client doit encore obtenir l'accord d'une personne
 * connectée, puis échanger le code avec son vérificateur PKCE. Seules les adresses de retour
 * admises s'inscrivent, et les inscriptions se comptent par adresse IP.
 */
final readonly class RegistrationController
{
    /** @var list<non-empty-string> */
    public const array GRANTS = ['authorization_code', 'refresh_token'];

    public const int NAME_LENGTH = 128;

    public const string DEFAULT_NAME = 'Client MCP';

    /**
     * @param list<non-empty-string> $scopes les portées que reçoit chaque client
     */
    public function __construct(
        private ClientManagerInterface $clients,
        private PasswordHasherInterface $secrets,
        private RateLimiterFactoryInterface $limiter,
        private ConnectorCallbacks $callbacks,
        private array $scopes,
    ) {
    }

    public function register(Request $request): JsonResponse
    {
        if (!$this->limiter->create($request->getClientIp() ?? '')->consume()->isAccepted()) {
            return new JsonResponse(['error' => 'too_many_requests', 'error_description' => 'Trop d\'inscriptions depuis cette adresse. Réessayer plus tard.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $data = json_decode($request->getContent() ?: '[]', true);

        if (!\is_array($data)) {
            return self::error('invalid_client_metadata', 'Le corps de la demande n\'est pas du JSON.');
        }

        $uris = $data['redirect_uris'] ?? null;

        if (!\is_array($uris) || !$this->callbacks->allowsAll($uris)) {
            return self::error('invalid_redirect_uri', \sprintf('Seules ces adresses de retour sont admises : %s.', implode(', ', $this->callbacks->allowed)));
        }

        $uris = array_values(array_intersect($this->callbacks->allowed, $uris));
        $name = \is_string($data['client_name'] ?? null) && '' !== trim($data['client_name']) ? mb_substr(trim($data['client_name']), 0, self::NAME_LENGTH) : self::DEFAULT_NAME;
        $requested = \is_array($data['grant_types'] ?? null) ? $data['grant_types'] : [];
        $grants = array_values(array_intersect(self::GRANTS, $requested));
        $grants = [] === $grants ? self::GRANTS : $grants;
        $identifier = bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(32));

        $client = new Client($name, $identifier, $this->secrets->hash($secret));
        $client->setActive(true);
        $client->setRedirectUris(...array_map(static fn (string $uri): RedirectUri => new RedirectUri($uri), $uris));
        $client->setGrants(...array_map(static fn (string $grant): Grant => new Grant($grant), $grants));
        $client->setScopes(...array_map(static fn (string $scope): Scope => new Scope($scope), $this->scopes));
        $this->clients->save($client);

        return new JsonResponse([
            'client_id' => $identifier,
            'client_secret' => $secret,
            'client_id_issued_at' => time(),
            'client_secret_expires_at' => 0,
            'client_name' => $name,
            'redirect_uris' => $uris,
            'grant_types' => $grants,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'client_secret_post',
            'scope' => implode(' ', $this->scopes),
        ], Response::HTTP_CREATED);
    }

    private static function error(string $error, string $description): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'error_description' => $description], Response::HTTP_BAD_REQUEST);
    }
}
