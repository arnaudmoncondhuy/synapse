<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

/**
 * Rend une réponse que la porte unique a déjà reçue et comptée, pour la boucle d'agent qui
 * attend une réponse encore à convertir.
 *
 * @internal
 */
final readonly class ConvertedResult implements ResultConverterInterface
{
    public function __construct(
        private ResultInterface $result,
    ) {
    }

    public function supports(Model $model): bool
    {
        return true;
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        return $this->result;
    }

    public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
    {
        return null;
    }
}
