<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use ArnaudMoncondhuy\Synapse\CallPatience;
use Google\Auth\FetchAuthTokenInterface;
use Google\Auth\HttpHandler\HttpClientCache;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface as PsrResponse;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\Component\HttpClient\Exception\TransportException;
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
 * permet, en tout comme entre deux morceaux, jeton compris.
 *
 * Un jeton que Google refuse ou ne donne pas se lit comme l'échec d'un fournisseur (accès refusé,
 * quota, panne, injoignable), sans rien du compte de service ni de l'erreur d'origine.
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

    /** Combien de secondes Google a pour rendre un jeton. */
    private const float TOKEN_WAIT = 10.0;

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
        $asked = $this->clock->now();
        $token = $this->token(min(self::TOKEN_WAIT, $seconds ?? self::TOKEN_WAIT));

        if (null !== $seconds) {
            $seconds = max(min(1.0, $seconds), $seconds - ((float) $this->clock->now()->format('U.u') - (float) $asked->format('U.u')));
            $options['timeout'] = min((float) ($options['timeout'] ?? $seconds), $seconds);
            $options['max_duration'] = min((float) ($options['max_duration'] ?? $seconds) ?: $seconds, $seconds);
        }

        return $this->client->request($method, $url, ['auth_bearer' => $token] + $options);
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

    private function token(float $wait): string
    {
        $now = $this->clock->now()->getTimestamp();

        if (null === $this->token || $now >= $this->expiresAt - self::MARGIN) {
            $fetched = $this->fetched($wait);
            $token = $fetched['access_token'] ?? null;

            if (!\is_string($token) || '' === $token) {
                throw new ServerException(null, 'Google n\'a pas délivré de jeton pour le compte de service.');
            }

            $this->token = $token;
            $this->expiresAt = isset($fetched['expires_at']) && is_numeric($fetched['expires_at'])
                ? (int) $fetched['expires_at']
                : $now + (isset($fetched['expires_in']) && is_numeric($fetched['expires_in']) ? (int) $fetched['expires_in'] : self::DEFAULT_LIFETIME);
        }

        return $this->token;
    }

    /**
     * @return array<mixed>
     */
    private function fetched(float $wait): array
    {
        try {
            $send = HttpHandlerFactory::build(HttpClientCache::getHttpClient());

            return $this->credentials->fetchAuthToken(static function (RequestInterface $request, array $options = []) use ($send, $wait): PsrResponse {
                $options['timeout'] = min((float) ($options['timeout'] ?? $wait) ?: $wait, $wait);

                return $send($request, $options);
            });
        } catch (\Throwable $failure) {
            throw self::readable($failure);
        }
    }

    /**
     * L'échec tel que la porte le lit, sans l'erreur d'origine : ses arguments peuvent porter la clé
     * privée.
     */
    private static function readable(#[\SensitiveParameter] \Throwable $failure): \Throwable
    {
        $answer = $failure instanceof BadResponseException ? $failure->getResponse() : null;

        if (null === $answer && $failure instanceof GuzzleException) {
            return new TransportException('Google n\'a pas pu être joint pour délivrer un jeton.');
        }

        if (null === $answer) {
            return \Exception::class === $failure::class
                ? new ServerException(null, 'Google a rendu un jeton illisible.')
                : new AuthenticationException(\sprintf('Le compte de service de Google ne se lit pas ou ne peut pas signer (%s) : vérifier sa clé, ou le fichier que nomme GOOGLE_APPLICATION_CREDENTIALS.', new \ReflectionClass($failure)->getShortName()));
        }

        $status = $answer->getStatusCode();

        return match (true) {
            $status < 400, 408 === $status => new TransportException(\sprintf('Google n\'a pas pu être joint pour délivrer un jeton (HTTP %d).', $status)),
            429 === $status => new RateLimitExceededException(),
            $status >= 500 => new ServerException($status, 'Google n\'a pas délivré de jeton.'),
            default => new AuthenticationException(\sprintf('Google refuse un jeton au compte de service (HTTP %d%s) : clé révoquée, compte supprimé ou droits retirés.', $status, self::codeOf($answer))),
        };
    }

    /** Le code d'erreur d'OAuth (« invalid_grant »), quand la réponse en porte un. */
    private static function codeOf(#[\SensitiveParameter] PsrResponse $answer): string
    {
        $body = json_decode((string) $answer->getBody(), true);
        $code = \is_array($body) ? ($body['error'] ?? null) : null;

        return \is_string($code) && 1 === preg_match('/^[a-z_]{1,40}$/D', $code) ? ', '.$code : '';
    }
}
