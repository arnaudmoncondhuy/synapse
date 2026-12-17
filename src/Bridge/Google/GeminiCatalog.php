<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use Symfony\AI\Platform\Bridge\VertexAi\Gemini\Model as GeminiModel;
use Symfony\AI\Platform\Bridge\VertexAi\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;

/**
 * Le catalogue des modèles de Vertex AI, ouvert à tout modèle Gemini que les réglages nomment.
 *
 * Google publie des modèles plus vite que le catalogue de Symfony AI ne les apprend : un nom
 * « gemini-… » qu'il ne connaît pas se sert comme un Gemini qui sait tout faire. C'est le
 * fournisseur qui dit ensuite, à l'appel, si le modèle existe.
 */
final class GeminiCatalog implements ModelCatalogInterface
{
    private const array CAPABILITIES = [
        Capability::INPUT_MESSAGES,
        Capability::INPUT_TEXT,
        Capability::INPUT_IMAGE,
        Capability::INPUT_PDF,
        Capability::INPUT_AUDIO,
        Capability::INPUT_VIDEO,
        Capability::INPUT_MULTIMODAL,
        Capability::OUTPUT_TEXT,
        Capability::OUTPUT_STREAMING,
        Capability::OUTPUT_STRUCTURED,
        Capability::TOOL_CALLING,
        Capability::THINKING,
    ];

    public function __construct(private readonly ModelCatalogInterface $known = new ModelCatalog())
    {
    }

    public function getModel(string $modelName): Model
    {
        try {
            return $this->known->getModel($modelName);
        } catch (ModelNotFoundException $unknown) {
            if (!str_starts_with($modelName, 'gemini-')) {
                throw $unknown;
            }

            return new GeminiModel($modelName, self::CAPABILITIES);
        }
    }

    public function getModels(): array
    {
        return $this->known->getModels();
    }
}
