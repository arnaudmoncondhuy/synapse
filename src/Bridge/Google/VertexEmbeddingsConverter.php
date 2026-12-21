<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\HttpStatusErrorHandlingTrait;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\AI\Platform\Vector\Vector;

/**
 * Lit la réponse de `batchEmbedContents` : une empreinte par texte, et les tokens envoyés quand
 * Google les compte (`usageMetadata.promptTokenCount`). Une erreur garde le code HTTP de Google,
 * pour que la porte sache si le fournisseur en est la cause ; rien de ce qu'il a écrit n'en sort.
 */
final class VertexEmbeddingsConverter implements ResultConverterInterface, TokenUsageExtractorInterface
{
    use HttpStatusErrorHandlingTrait;

    public function supports(Model $model): bool
    {
        return true;
    }

    public function convert(RawResultInterface $result, array $options = []): VectorResult
    {
        if ($result instanceof RawHttpResult) {
            $response = $result->getObject();
            $this->throwOnHttpError($response);
            $status = $response->getStatusCode();

            if ($status >= 400) {
                throw new RuntimeException(\sprintf('Vertex AI a refusé les empreintes (HTTP %d).', $status), $status);
            }
        }

        $data = $result->getData();
        $embeddings = \is_array($data['embeddings'] ?? null) ? $data['embeddings'] : null;

        if (null === $embeddings) {
            throw new RuntimeException('La réponse de Vertex AI ne contient aucune empreinte.');
        }

        $vectors = [];

        foreach ($embeddings as $embedding) {
            $values = \is_array($embedding) && \is_array($embedding['values'] ?? null) ? array_values($embedding['values']) : [];

            if ([] === $values) {
                throw new RuntimeException('Vertex AI a rendu une empreinte vide.');
            }

            $vectors[] = new Vector(array_map(static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0, $values));
        }

        return new VectorResult($vectors);
    }

    public function getTokenUsageExtractor(): TokenUsageExtractorInterface
    {
        return $this;
    }

    public function extract(RawResultInterface $rawResult, array $options = []): ?TokenUsageInterface
    {
        try {
            $data = $rawResult->getData();
        } catch (\Throwable) {
            return null;
        }

        $tokens = \is_array($data['usageMetadata'] ?? null) ? (int) ($data['usageMetadata']['promptTokenCount'] ?? 0) : 0;

        return $tokens > 0 ? new TokenUsage(promptTokens: $tokens, totalTokens: $tokens) : null;
    }
}
