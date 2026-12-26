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

    private const array FIELDS = ['client_email', 'private_key', 'project_id', 'private_key_id'];

    /** Le nom d'un projet : il fait partie de l'adresse appelée. */
    private const string PROJECT = '/^[a-z0-9][a-z0-9.:-]*$/iD';

    /** La plus petite clé avec laquelle un jeton se signe, en bits. */
    private const int SMALLEST_KEY = 2048;

    private ?VertexPlatforms $served = null;

    /** L'empreinte du compte avec lequel les plateformes sont préparées. */
    private string $print = '';

    /**
     * @param ?non-empty-string                                         $projectId   le projet Google Cloud qui paie les appels ; nul, celui du compte de service
     * @param ?\Closure(array<string, string>): FetchAuthTokenInterface $credentials ce qui demande les jetons d'un compte de service ; nul, le paquet google/auth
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
     * Seuls les champs qui signent un jeton et le projet sont repris du compte, chacun vérifié.
     *
     * @return array{array<string, string>, non-empty-string} le compte de service, et le projet qui paie
     *
     * @throws MissingProviderKey
     */
    private function accountOf(#[\SensitiveParameter] string $key): array
    {
        $given = json_decode($key, true);

        if (!\is_array($given)) {
            throw $this->unusable('ce n\'est pas le texte JSON d\'un compte de service');
        }

        $account = [];

        foreach (self::FIELDS as $field) {
            $value = $given[$field] ?? '';

            if (!\is_string($value)) {
                throw $this->unusable(\sprintf('« %s » n\'y est pas un texte', $field));
            }

            if ('' !== $value) {
                $account[$field] = $value;
            }
        }

        $project = $this->projectId ?? $account['project_id'] ?? null;

        if (!isset($account['client_email'], $account['private_key'], $project)) {
            $missing = array_keys(array_filter(['client_email' => !isset($account['client_email']), 'private_key' => !isset($account['private_key']), 'project_id' => null === $project]));

            throw $this->unusable(\sprintf('ce n\'est pas un compte de service entier, il y manque « %s »', implode(' », « ', $missing)));
        }

        if (isset($account['project_id']) && 1 !== preg_match(self::PROJECT, $account['project_id'])) {
            throw $this->unusable('son « project_id » n\'est pas le nom d\'un projet');
        }

        $this->checkPrivateKey($account['private_key']);

        return [$account, $project];
    }

    /**
     * @throws MissingProviderKey
     */
    private function checkPrivateKey(#[\SensitiveParameter] string $key): void
    {
        if (!str_starts_with($key, '-----BEGIN')) {
            throw $this->unusable('sa « private_key » n\'est pas un texte PEM (« -----BEGIN… »)');
        }

        $read = openssl_pkey_get_private($key);
        $details = false === $read ? false : openssl_pkey_get_details($read);

        if (false === $details) {
            throw $this->unusable('sa « private_key » ne se lit pas');
        }

        if (\OPENSSL_KEYTYPE_RSA !== $details['type'] || $details['bits'] < self::SMALLEST_KEY) {
            throw $this->unusable(\sprintf('sa « private_key » n\'est pas une clé RSA d\'au moins %d bits', self::SMALLEST_KEY));
        }
    }

    private function unusable(string $why): MissingProviderKey
    {
        return MissingProviderKey::unusable($this->name, $why);
    }
}
