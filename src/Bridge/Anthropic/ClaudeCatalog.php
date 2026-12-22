<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Anthropic;

use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\Anthropic\ModelCatalog;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;

/**
 * Le catalogue des modèles d'Anthropic, ouvert à tout modèle Claude que les réglages nomment.
 *
 * Anthropic publie des modèles plus vite que le catalogue de Symfony AI ne les apprend : un nom
 * « claude-… » qu'il ne connaît pas se sert comme un Claude récent. C'est le fournisseur qui dit
 * ensuite, à l'appel, si le modèle existe.
 */
final class ClaudeCatalog implements ModelCatalogInterface
{
    private const array CAPABILITIES = [
        Capability::INPUT_MESSAGES,
        Capability::INPUT_IMAGE,
        Capability::INPUT_PDF,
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
            if (!str_starts_with($modelName, 'claude-')) {
                throw $unknown;
            }

            return new Claude($modelName, self::CAPABILITIES);
        }
    }

    public function getModels(): array
    {
        return $this->known->getModels();
    }
}
