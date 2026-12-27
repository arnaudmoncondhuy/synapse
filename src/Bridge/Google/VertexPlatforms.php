<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use ArnaudMoncondhuy\Synapse\Gateway\BatchesEmbeddings;
use ArnaudMoncondhuy\Synapse\Gateway\KeyedPlatform;
use ArnaudMoncondhuy\Synapse\Gateway\RegionalPlatform;
use ArnaudMoncondhuy\Synapse\MissingProviderKey;
use Symfony\AI\Platform\Bridge\Generic\Factory as OpenFactory;
use Symfony\AI\Platform\Bridge\VertexAi\Factory;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Vertex AI, servi depuis la région que les réglages de chaque modèle disent : « eu » et
 * « global » regroupent plusieurs régions, « europe-west4 » n'en est qu'une.
 *
 * Une plateforme se prépare par région, à la première demande, avec le client qui porte le jeton
 * du compte de service. Les modèles ouverts de la région (un nom « éditeur/modèle ») passent par
 * sa porte compatible OpenAI, quand le paquet symfony/ai-generic-platform est installé. Les modèles
 * d'empreintes passent par `batchEmbedContents` ({@see VertexEmbeddings}), {@see VertexEmbeddings::BATCH}
 * textes au plus par appel.
 */
final class VertexPlatforms implements RegionalPlatform, BatchesEmbeddings, KeyedPlatform
{
    /** Une région : « eu », « global », « europe-west4 ». Elle fait partie de l'adresse appelée. */
    public const string REGION = '/^[a-z]+(?:-[a-z]+\d+)?$/D';

    /** @var array<string, PlatformInterface> */
    private array $platforms = [];

    /**
     * @param non-empty-string $projectId le projet Google Cloud qui paie les appels
     */
    public function __construct(
        private readonly string $projectId,
        private readonly HttpClientInterface $httpClient,
        private readonly ?EventDispatcherInterface $events = null,
    ) {
    }

    public function in(string $region): PlatformInterface
    {
        $region = self::checked(strtolower($region));

        return $this->platforms[$region] ??= new VertexRegion(
            Factory::createPlatform(
                location: $region,
                projectId: $this->projectId,
                httpClient: $this->httpClient,
                modelCatalog: new GeminiCatalog(),
                eventDispatcher: $this->events,
            ),
            new LazyPlatform(fn (): PlatformInterface => $this->openIn($region)),
            new LazyPlatform(fn (): PlatformInterface => $this->embeddingsIn($region)),
        );
    }

    public function embeddingBatch(string $model): int
    {
        return VertexEmbeddings::BATCH;
    }

    public function checkKey(): void
    {
        if ('' === trim($this->projectId)) {
            throw MissingProviderKey::blank('synapse.platform.vertexai', 'synapse.vertex.project_id');
        }
    }

    /**
     * @param non-empty-string $region
     */
    private function embeddingsIn(string $region): PlatformInterface
    {
        return new Platform(
            [new Provider('vertexai-embeddings', [new VertexEmbeddings($this->httpClient, $region, $this->projectId)], [new VertexEmbeddingsConverter()], new FallbackModelCatalog(), null, $this->events)],
            new CatalogBasedModelRouter(),
            $this->events,
        );
    }

    /**
     * L'adresse de la porte compatible OpenAI d'une région : « global » est servie par l'adresse
     * sans région, les autres par la leur.
     */
    public function openAddressIn(string $region): string
    {
        $region = self::checked($region);
        $host = 'global' === $region ? 'aiplatform.googleapis.com' : $region.'-aiplatform.googleapis.com';

        return \sprintf('https://%s/v1/projects/%s/locations/%s/endpoints/openapi', $host, $this->projectId, $region);
    }

    /**
     * La région, si c'en est une : un autre texte mènerait la clé et l'échange vers une autre machine.
     *
     * @return non-empty-string
     *
     * @throws \InvalidArgumentException
     */
    private static function checked(string $region): string
    {
        if ('' === $region || 1 !== preg_match(self::REGION, $region)) {
            throw new \InvalidArgumentException('Une région de Vertex AI s\'écrit comme « eu », « global » ou « europe-west4 ».');
        }

        return $region;
    }

    private function openIn(string $region): PlatformInterface
    {
        if (!class_exists(OpenFactory::class)) {
            throw new \LogicException('Un modèle ouvert de Vertex AI demande le paquet symfony/ai-generic-platform.');
        }

        return OpenFactory::createPlatform(
            baseUrl: $this->openAddressIn($region),
            httpClient: $this->httpClient,
            eventDispatcher: $this->events,
            supportsEmbeddings: false,
            completionsPath: '/chat/completions',
            name: 'vertexai-open',
        );
    }
}
