<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;

/**
 * Vertex AI dans une région : Gemini par la porte de Google, les modèles ouverts — un nom
 * « éditeur/modèle », comme « openai/gpt-oss-120b-maas » — par la porte compatible OpenAI de la
 * même région, et les modèles d'empreintes — un nom qui contient « embedding », ou un modèle
 * d'empreintes du catalogue du paquet — par leur propre porte.
 */
final readonly class VertexRegion implements PlatformInterface
{
    public function __construct(
        private PlatformInterface $gemini,
        private PlatformInterface $open,
        private ?PlatformInterface $embeddings = null,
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

    /**
     * Si ce nom désigne un modèle d'empreintes.
     */
    public static function isEmbedding(string $model): bool
    {
        return !self::isOpen($model) && (str_contains($model, 'embedding') || KnownModel::EMBEDDING === KnownModels::find($model)?->kind);
    }

    private function doorOf(string|Model $model): PlatformInterface
    {
        $name = $model instanceof Model ? $model->getName() : $model;

        return match (true) {
            self::isOpen($name) => $this->open,
            null !== $this->embeddings && self::isEmbedding($name) => $this->embeddings,
            default => $this->gemini,
        };
    }
}
