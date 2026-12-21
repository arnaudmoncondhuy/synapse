<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use ArnaudMoncondhuy\Synapse\CallPatience;
use Google\Auth\FetchAuthTokenInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Le client HTTP qui porte le jeton du compte de service Google, renouvelé avant qu'il n'expire.
 *
 * Un jeton Google vaut une heure. Posé une fois pour toutes à la construction de la plateforme, il
 * expirerait dans un processus qui dure : un worker, un serveur qui garde l'application chargée.
 * Il est donc posé à chaque requête, et redemandé à Google quelques minutes avant son terme. Il
 * remplace toute clé que la plateforme aurait posée.
 *
 * Une requête partie pendant une patience ({@see CallPatience}) n'attend pas plus que ce qu'elle
 * permet, en tout comme entre deux morceaux.
 *
 * Il se donne comme client HTTP à la plateforme Vertex AI de Symfony AI ; il demande le paquet
 * google/auth.
 */
final class GoogleTokenHttpClient implements HttpClientInterface
{
    /**
     * Combien de secondes avant son terme un jeton est redemandé : une requête partie juste avant
     * l'échéance ne doit pas arriver avec un jeton mort.
     */
    private const int MARGIN = 300;

    private const int DEFAULT_LIFETIME = 3600;

    private ?string $token = null;

    private int $expiresAt = 0;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly FetchAuthTokenInterface $credentials,
        private readonly ClockInterface $clock,
        private readonly ?CallPatience $patience = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $seconds = $this->patience?->seconds();

        if (null !== $seconds) {
            $options['timeout'] = min((float) ($options['timeout'] ?? $seconds), $seconds);
            $options['max_duration'] = min((float) ($options['max_duration'] ?? $seconds) ?: $seconds, $seconds);
        }

        return $this->client->request($method, $url, ['auth_bearer' => $this->token()] + $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->client->withOptions($options), $this->credentials, $this->clock, $this->patience);
    }

    private function token(): string
    {
        $now = $this->clock->now()->getTimestamp();

        if (null === $this->token || $now >= $this->expiresAt - self::MARGIN) {
            $fetched = $this->credentials->fetchAuthToken();
            $token = $fetched['access_token'] ?? null;

            if (!\is_string($token) || '' === $token) {
                throw new \RuntimeException('Google n\'a pas délivré de jeton pour le compte de service.');
            }

            $this->token = $token;
            $this->expiresAt = isset($fetched['expires_at']) && is_numeric($fetched['expires_at'])
                ? (int) $fetched['expires_at']
                : $now + (isset($fetched['expires_in']) && is_numeric($fetched['expires_in']) ? (int) $fetched['expires_in'] : self::DEFAULT_LIFETIME);
        }

        return $this->token;
    }
}
