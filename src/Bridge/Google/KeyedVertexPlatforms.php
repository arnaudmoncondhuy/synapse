<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use ArnaudMoncondhuy\Synapse\CallPatience;
use ArnaudMoncondhuy\Synapse\Gateway\BatchesEmbeddings;
use ArnaudMoncondhuy\Synapse\Gateway\KeyedPlatform;
use ArnaudMoncondhuy\Synapse\Gateway\KeyReading;
use ArnaudMoncondhuy\Synapse\Gateway\RegionalPlatform;
use ArnaudMoncondhuy\Synapse\MissingProviderKey;
use ArnaudMoncondhuy\Synapse\ProviderKeys;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\FetchAuthTokenInterface;
use Psr\Clock\ClockInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Vertex AI ({@see VertexPlatforms}) avec le compte de service que l'application donne à chaque
 * appel, par son texte JSON. Un compte changé sert dès l'appel suivant, avec un jeton neuf : celui
 * de l'ancien compte est oublié avec lui.
 */
final class KeyedVertexPlatforms implements RegionalPlatform, BatchesEmbeddings, KeyedPlatform
{
    private const string SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    private ?VertexPlatforms $served = null;

    /** L'empreinte du compte avec lequel les plateformes sont préparées. */
    private string $print = '';

    /**
     * @param ?non-empty-string                                        $projectId   le projet Google Cloud qui paie les appels ; nul, celui du compte de service
     * @param ?\Closure(array<string, mixed>): FetchAuthTokenInterface $credentials ce qui demande les jetons d'un compte de service ; nul, le paquet google/auth
     */
    public function __construct(
        private readonly ProviderKeys $keys,
        private readonly string $name,
        private readonly ?string $projectId,
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface $clock,
        private readonly ?CallPatience $patience = null,
        private readonly ?EventDispatcherInterface $events = null,
        private readonly ?\Closure $credentials = null,
    ) {
    }

    public function in(string $region): PlatformInterface
    {
        $key = KeyReading::of($this->keys, $this->name);
        $print = hash('sha256', $key);

        if (null === $this->served || $print !== $this->print) {
            [$account, $project] = $this->accountOf($key);
            $credentials = null === $this->credentials ? new ServiceAccountCredentials(self::SCOPE, $account) : ($this->credentials)($account);
            $this->served = new VertexPlatforms($project, new GoogleTokenHttpClient($this->httpClient, $credentials, $this->clock, $this->patience), $this->events);
            $this->print = $print;
        }

        return $this->served->in($region);
    }

    public function embeddingBatch(string $model): int
    {
        return VertexEmbeddings::BATCH;
    }

    public function checkKey(): void
    {
        $this->accountOf(KeyReading::of($this->keys, $this->name));
    }

    /**
     * @return array{array<string, mixed>, non-empty-string} le compte de service, et le projet qui paie
     *
     * @throws MissingProviderKey
     */
    private function accountOf(#[\SensitiveParameter] string $key): array
    {
        $account = json_decode($key, true);

        if (!\is_array($account)) {
            throw MissingProviderKey::unusable($this->name, 'ce n\'est pas le texte JSON d\'un compte de service');
        }

        foreach (['client_email', 'private_key', ...null === $this->projectId ? ['project_id'] : []] as $field) {
            if (!\is_string($account[$field] ?? null) || '' === $account[$field]) {
                throw MissingProviderKey::unusable($this->name, \sprintf('ce n\'est pas un compte de service entier, il y manque « %s »', $field));
            }
        }

        if (false === openssl_pkey_get_private($account['private_key'])) {
            throw MissingProviderKey::unusable($this->name, 'sa « private_key » ne se lit pas');
        }

        return [$account, $this->projectId ?? $account['project_id']];
    }
}
