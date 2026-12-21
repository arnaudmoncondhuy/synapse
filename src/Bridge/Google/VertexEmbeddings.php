<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use ArnaudMoncondhuy\Synapse\EmbeddingTask;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use Symfony\AI\Platform\Bridge\VertexAi\RegionAwareTrait;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Les empreintes des modèles Gemini Embedding de Vertex AI, par `batchEmbedContents`.
 *
 * Ces modèles ne prennent pas de type de tâche : la tâche s'écrit devant le texte, comme Google le
 * demande — « title: … | text: … » pour un morceau à ranger, « task: search result | query: … »
 * pour une recherche. L'application ne voit jamais ces préfixes.
 */
final readonly class VertexEmbeddings implements ModelClientInterface
{
    use RegionAwareTrait;

    /** Combien de textes partent en un appel. */
    public const int BATCH = 50;

    /**
     * @param non-empty-string $location
     * @param non-empty-string $projectId
     */
    public function __construct(
        private HttpClientInterface $httpClient,
        private string $location,
        private string $projectId,
    ) {
    }

    public function supports(Model $model): bool
    {
        return true;
    }

    /**
     * @param array<mixed>|string  $payload les textes, dans l'ordre
     * @param array<string, mixed> $options
     */
    public function request(Model $model, array|string $payload, array $options = []): RawHttpResult
    {
        $texts = \is_array($payload) ? array_values($payload) : [$payload];
        $titles = \is_array($options[Gateway::EMBEDDING_TITLES] ?? null) ? array_values($options[Gateway::EMBEDDING_TITLES]) : [];
        $document = EmbeddingTask::Document->value === ($options[Gateway::EMBEDDING_TASK] ?? null);
        $dimensions = $options[Gateway::EMBEDDING_DIMENSIONS] ?? null;

        $requests = [];

        foreach ($texts as $index => $text) {
            $request = ['content' => ['parts' => [['text' => self::prefixed((string) $text, $document, $titles[$index] ?? null)]]]];

            if (\is_int($dimensions)) {
                $request['outputDimensionality'] = $dimensions;
            }

            $requests[] = $request;
        }

        return new RawHttpResult($this->httpClient->request('POST', self::getEndpoint($this->location, $this->projectId, $model->getName(), 'batchEmbedContents'), [
            'timeout' => 60,
            'json' => ['requests' => $requests],
        ]));
    }

    public static function prefixed(string $text, bool $document, mixed $title): string
    {
        if (!$document) {
            return 'task: search result | query: '.$text;
        }

        $title = \is_string($title) ? trim($title) : '';

        return 'title: '.('' === $title ? 'none' : $title).' | text: '.$text;
    }
}
