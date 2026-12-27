<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Ovh;

use ArnaudMoncondhuy\Synapse\Gateway\BatchesEmbeddings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\KeyedPlatform;
use ArnaudMoncondhuy\Synapse\MissingProviderKey;
use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Les modèles d'OVH AI Endpoints, hébergés en France, par leur porte compatible OpenAI.
 *
 * Les options que la porte du paquet se donne à elle-même (`synapse_…`) n'en sortent pas : ni la
 * tâche d'une empreinte, ni les titres des morceaux ne partent chez OVH. La longueur des empreintes
 * n'y est pas réglable : en demander une autre que celle du modèle est refusé avant le départ.
 */
final readonly class OvhPlatform implements PlatformInterface, BatchesEmbeddings, KeyedPlatform
{
    public const string ADDRESS = 'https://oai.endpoints.kepler.ai.cloud.ovh.net';

    /** Combien de textes OVH accepte en un appel d'empreintes. */
    public const int BATCH = 25;

    private const string INTERNAL = 'synapse_';

    private PlatformInterface $platform;

    private bool $keyless;

    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        HttpClientInterface $httpClient,
        ?EventDispatcherInterface $events = null,
    ) {
        $this->keyless = '' === trim($apiKey);
        $this->platform = Factory::createPlatform(
            baseUrl: self::ADDRESS,
            apiKey: $apiKey,
            httpClient: $httpClient,
            modelCatalog: new OvhCatalog(),
            contract: Contract::create([new OvhToolNormalizer()]),
            eventDispatcher: $events,
            name: 'ovh',
        );
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        if (isset($options[Gateway::EMBEDDING_DIMENSIONS])) {
            throw new \InvalidArgumentException(\sprintf('OVH rend les empreintes du modèle « %s » à leur seule longueur : une autre ne se demande pas.', $model instanceof Model ? $model->getName() : $model));
        }

        return $this->platform->invoke($model, $input, array_filter($options, static fn (string $name): bool => !str_starts_with($name, self::INTERNAL), \ARRAY_FILTER_USE_KEY));
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }

    public function embeddingBatch(string $model): int
    {
        return self::BATCH;
    }

    public function checkKey(): void
    {
        if ($this->keyless) {
            throw MissingProviderKey::blank('synapse.platform.ovh', 'synapse.ovh.api_key');
        }
    }
}
