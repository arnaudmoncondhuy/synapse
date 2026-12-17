<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

/**
 * Un fournisseur qui a répondu, et compté, mais dont la réponse ne se lit pas.
 */
final readonly class UnreadableConverter implements ResultConverterInterface, TokenUsageExtractorInterface
{
    public function __construct(
        private TokenUsage $usage,
    ) {
    }

    public function supports(Model $model): bool
    {
        return true;
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        throw new RuntimeException('Réponse illisible.');
    }

    public function getTokenUsageExtractor(): TokenUsageExtractorInterface
    {
        return $this;
    }

    public function extract(RawResultInterface $rawResult, array $options = []): TokenUsage
    {
        return $this->usage;
    }
}
