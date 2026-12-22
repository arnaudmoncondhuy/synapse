<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

use ArnaudMoncondhuy\Synapse\AddedServerRefused;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * La connexion à un serveur MCP par OAuth 2.1, telle que la spécification de MCP la décrit : la
 * découverte (RFC 9728, puis RFC 8414 ou OpenID Connect), l'inscription du client (RFC 7591), le
 * code avec PKCE, l'échange et le renouvellement du jeton, demandés pour ce serveur seul (RFC 8707).
 *
 * Les phrases levées ne citent rien de ce que le serveur a écrit.
 *
 * @internal
 */
final readonly class OauthClient
{
    /** La plus longue valeur gardée d'un serveur : un jeton, un identifiant. */
    private const int VALUE = 16_384;

    public function __construct(
        private GuardedHttpClient $http,
        private AddressGuard $guard,
    ) {
    }

    /**
     * @throws AddedServerRefused
     */
    public function discover(string $url): OauthServer
    {
        $http = $this->http->fromServer($url);
        [$resourceMetadata, $scope] = $this->challenge($url);
        $parts = AddressGuard::parts($url) ?? throw self::none();
        $path = rtrim($parts['path'], '/');
        $candidates = array_values(array_unique(array_filter([
            $resourceMetadata,
            $parts['origin'].'/.well-known/oauth-protected-resource'.$path,
            $parts['origin'].'/.well-known/oauth-protected-resource',
        ])));
        $resource = null;

        foreach ($candidates as $candidate) {
            $read = self::json($http, $candidate);

            if (null !== $read && self::covers($read['resource'] ?? null, $parts)) {
                $resource = $read;

                break;
            }
        }

        $issuer = $parts['origin'];

        if (null !== $resource) {
            $issuers = self::texts($resource['authorization_servers'] ?? null);
            $issuer = $issuers[0] ?? $issuer;
        }

        $known = AddressGuard::parts($issuer) ?? throw self::none();
        $at = rtrim($known['path'], '/');
        $metadata = null;

        foreach (array_unique([
            $known['origin'].'/.well-known/oauth-authorization-server'.$at,
            $known['origin'].'/.well-known/openid-configuration'.$at,
            $known['origin'].$at.'/.well-known/openid-configuration',
        ]) as $candidate) {
            $read = self::json($http, $candidate);

            if (null !== $read && \is_string($read['issuer'] ?? null) && rtrim($read['issuer'], '/') === rtrim($issuer, '/')) {
                $metadata = $read;

                break;
            }
        }

        if (null === $metadata) {
            throw self::none();
        }

        $endpoint = function (string $name) use ($metadata, $url): ?string {
            $address = $metadata[$name] ?? null;

            if (!\is_string($address)) {
                return null;
            }

            $at = AddressGuard::parts($address);

            return null !== $at && ('https' === $at['scheme'] || ($this->guard->opened($url) && $this->guard->opened($address))) ? $address : null;
        };

        $authorization = $endpoint('authorization_endpoint');
        $token = $endpoint('token_endpoint');

        if (null === $authorization || null === $token || !\in_array('S256', self::texts($metadata['code_challenge_methods_supported'] ?? null), true)) {
            throw self::none();
        }

        $scopes = null !== $scope ? self::texts(explode(' ', $scope)) : self::texts($resource['scopes_supported'] ?? null);

        if ([] !== $scopes && \in_array('offline_access', self::texts($metadata['scopes_supported'] ?? null), true)) {
            $scopes[] = 'offline_access';
        }

        return new OauthServer(
            $metadata['issuer'],
            $authorization,
            $token,
            $endpoint('registration_endpoint'),
            \is_string($resource['resource'] ?? null) ? $resource['resource'] : $parts['origin'].$path,
            array_values(array_unique($scopes)),
            self::texts($metadata['token_endpoint_auth_methods_supported'] ?? null) ?: ['client_secret_basic'],
            true === ($metadata['authorization_response_iss_parameter_supported'] ?? null),
        );
    }

    /**
     * Inscrit l'application auprès du serveur, qui lui donne un identifiant, et parfois un secret.
     *
     * @return array{id: string, secret: ?string, method: string}
     *
     * @throws AddedServerRefused
     */
    public function register(string $url, OauthServer $server, string $application, string $callback): array
    {
        if (null === $server->registrationEndpoint) {
            throw new AddedServerRefused(AddedServerRefused::CLIENT_NEEDED, 'Ce service n\'inscrit pas les applications tout seul : il faut lui demander un identifiant de client, et son secret s\'il en donne un.');
        }

        $method = \in_array('none', $server->methods, true) ? 'none' : (\in_array('client_secret_basic', $server->methods, true) ? 'client_secret_basic' : 'client_secret_post');

        try {
            $response = $this->http->fromServer($url)->request('POST', $server->registrationEndpoint, [
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                'body' => json_encode([
                    'client_name' => $application,
                    'redirect_uris' => [$callback],
                    'grant_types' => ['authorization_code', 'refresh_token'],
                    'response_types' => ['code'],
                    'token_endpoint_auth_method' => $method,
                ] + ([] === $server->scopes ? [] : ['scope' => implode(' ', $server->scopes)]), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            ]);
            $given = $response->getStatusCode() < 300 ? $response->toArray(false) : [];
        } catch (ExceptionInterface|\JsonException) {
            throw self::unreachable();
        }

        $id = self::value($given['client_id'] ?? null);

        if (null === $id) {
            throw new AddedServerRefused(AddedServerRefused::CLIENT_NEEDED, 'Ce service a refusé d\'inscrire l\'application : il faut lui demander un identifiant de client, et son secret s\'il en donne un.');
        }

        $secret = self::value($given['client_secret'] ?? null);
        $chosen = \is_string($given['token_endpoint_auth_method'] ?? null) ? $given['token_endpoint_auth_method'] : $method;

        return ['id' => $id, 'secret' => $secret, 'method' => null === $secret ? 'none' : ('client_secret_post' === $chosen ? 'client_secret_post' : 'client_secret_basic')];
    }

    /**
     * L'adresse où la personne donne son accord.
     */
    public static function authorizationUrl(OauthServer $server, string $client, string $callback, string $state, #[\SensitiveParameter] string $verifier): string
    {
        return $server->authorizationEndpoint.(str_contains($server->authorizationEndpoint, '?') ? '&' : '?').http_build_query([
            'response_type' => 'code',
            'client_id' => $client,
            'redirect_uri' => $callback,
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => $server->resource,
        ] + ([] === $server->scopes ? [] : ['scope' => implode(' ', $server->scopes)]), '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * Le jeton que donne le point de jeton, pour un code ou un jeton de renouvellement.
     *
     * @param array<string, string>                              $grant
     * @param array{id: string, secret: ?string, method: string} $client
     *
     * @return array{access: string, refresh: ?string, seconds: ?int}
     *
     * @throws AddedServerRefused {@see AddedServerRefused::DENIED} quand le serveur refuse, {@see AddedServerRefused::UNREACHABLE} quand il ne répond pas
     */
    public function token(string $url, string $endpoint, #[\SensitiveParameter] array $grant, #[\SensitiveParameter] array $client, string $resource): array
    {
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'];
        $body = $grant + ['resource' => $resource];

        if ('client_secret_basic' === $client['method'] && null !== $client['secret']) {
            $headers['Authorization'] = 'Basic '.base64_encode(rawurlencode($client['id']).':'.rawurlencode($client['secret']));
        } else {
            $body['client_id'] = $client['id'];

            if (null !== $client['secret']) {
                $body['client_secret'] = $client['secret'];
            }
        }

        try {
            $response = $this->http->fromServer($url)->request('POST', $endpoint, ['headers' => $headers, 'body' => http_build_query($body, '', '&')]);
            $status = $response->getStatusCode();

            if (429 === $status || $status >= 500) {
                throw self::unreachable();
            }

            $given = $status < 300 ? $response->toArray(false) : [];
        } catch (ExceptionInterface) {
            throw self::unreachable();
        }

        $access = self::value($given['access_token'] ?? null);

        if (null === $access || (isset($given['token_type']) && (!\is_string($given['token_type']) || 'bearer' !== strtolower($given['token_type'])))) {
            throw new AddedServerRefused(AddedServerRefused::DENIED, 'Le service n\'a pas accepté la connexion.');
        }

        return [
            'access' => $access,
            'refresh' => self::value($given['refresh_token'] ?? null),
            'seconds' => is_numeric($given['expires_in'] ?? null) ? max(0, min(315_360_000, (int) $given['expires_in'])) : null,
        ];
    }

    /**
     * Ce que le serveur MCP dit de sa connexion quand on l'appelle sans clé.
     *
     * @return array{?string, ?string} l'adresse où il la décrit, et ce qu'il demande
     *
     * @throws AddedServerRefused
     */
    private function challenge(string $url): array
    {
        try {
            $response = $this->http->request('POST', $url, [
                'headers' => ['Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json'],
                'body' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => McpHttpClient::PROTOCOL, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'synapse', 'version' => '1.0']]], \JSON_THROW_ON_ERROR),
            ]);
            $status = $response->getStatusCode();
            $said = implode(', ', $response->getHeaders(false)['www-authenticate'] ?? []);
            $response->cancel();
        } catch (ExceptionInterface|\JsonException) {
            throw self::unreachable();
        }

        if (401 !== $status) {
            return [null, null];
        }

        $of = static fn (string $name): ?string => 1 === preg_match('/(?:^|[\s,])'.$name.'\s*=\s*"([^"\\\\]{1,2000})"/i', $said, $found) ? $found[1] : null;

        return [$of('resource_metadata'), $of('scope')];
    }

    /**
     * Le document JSON à cette adresse ; nul quand il n'y en a pas.
     *
     * @return array<mixed>|null
     */
    private static function json(GuardedHttpClient $http, string $url): ?array
    {
        try {
            $response = $http->request('GET', $url, ['headers' => ['Accept' => 'application/json']]);

            return self::succeeded($response) ? $response->toArray(false) : null;
        } catch (ExceptionInterface) {
            return null;
        }
    }

    private static function succeeded(ResponseInterface $response): bool
    {
        if (200 === $response->getStatusCode()) {
            return true;
        }

        $response->cancel();

        return false;
    }

    /**
     * Si cette description est bien celle du serveur appelé : la même origine, et un chemin qui le
     * contient.
     *
     * @param array{scheme: string, host: string, origin: string, path: string} $server
     */
    private static function covers(mixed $resource, array $server): bool
    {
        $described = \is_string($resource) ? AddressGuard::parts($resource) : null;

        return null !== $described
            && $described['origin'] === $server['origin']
            && str_starts_with(rtrim($server['path'], '/').'/', rtrim($described['path'], '/').'/');
    }

    /**
     * @return list<string>
     */
    private static function texts(mixed $values): array
    {
        return array_values(array_filter(\is_array($values) ? $values : [], static fn (mixed $value): bool => \is_string($value) && 1 === preg_match('/^[!-~]{1,2000}$/', $value)));
    }

    /**
     * Une valeur qui tient dans un en-tête ; nulle sinon.
     */
    private static function value(mixed $value): ?string
    {
        return \is_string($value) && \strlen($value) <= self::VALUE && 1 === preg_match('/^[\x20-\x7E]+$/', $value) ? $value : null;
    }

    private static function none(): AddedServerRefused
    {
        return new AddedServerRefused(AddedServerRefused::NO_OAUTH, 'Ce service ne propose pas de connexion que l\'application sait mener. S\'il donne une clé, elle peut servir.');
    }

    private static function unreachable(): AddedServerRefused
    {
        return new AddedServerRefused(AddedServerRefused::UNREACHABLE, 'Ce service ne répond pas. Il est peut-être arrêté : c\'est à réessayer plus tard.');
    }
}
