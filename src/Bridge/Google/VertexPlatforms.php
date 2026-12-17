<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use ArnaudMoncondhuy\Synapse\Gateway\RegionalPlatform;
use Symfony\AI\Platform\Bridge\VertexAi\Factory;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Vertex AI, servi depuis la région que les réglages de chaque modèle disent : « eu » et
 * « global » regroupent plusieurs régions, « europe-west4 » n'en est qu'une.
 *
 * Une plateforme se prépare par région, à la première demande, avec le client qui porte le jeton
 * du compte de service.
 */
final class VertexPlatforms implements RegionalPlatform
{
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
        $region = strtolower($region);

        return $this->platforms[$region] ??= Factory::createPlatform(
            location: $region,
            projectId: $this->projectId,
            httpClient: $this->httpClient,
            modelCatalog: new GeminiCatalog(),
            eventDispatcher: $this->events,
        );
    }
}
