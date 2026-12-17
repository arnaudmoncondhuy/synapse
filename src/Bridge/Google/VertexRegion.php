<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;

/**
 * Vertex AI dans une région : Gemini par la porte de Google, et les modèles ouverts — un nom
 * « éditeur/modèle », comme « openai/gpt-oss-120b-maas » — par la porte compatible OpenAI de la
 * même région.
 */
final readonly class VertexRegion implements PlatformInterface
{
    public function __construct(
        private PlatformInterface $gemini,
        private PlatformInterface $open,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        return $this->doorOf($model)->invoke($model, $input, $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->gemini->getModelCatalog();
    }

    /**
     * Si ce nom désigne un modèle ouvert, servi par la porte compatible OpenAI.
     */
    public static function isOpen(string $model): bool
    {
        return str_contains($model, '/');
    }

    private function doorOf(string|Model $model): PlatformInterface
    {
        return self::isOpen($model instanceof Model ? $model->getName() : $model) ? $this->open : $this->gemini;
    }
}
