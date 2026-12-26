<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Ovh;

use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Generic\EmbeddingsModel;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;

/**
 * Le catalogue des modèles d'OVH, ouvert à tout nom que les réglages donnent : un modèle
 * d'empreintes du catalogue du paquet passe par la porte des empreintes, tout autre par celle des
 * conversations. C'est OVH qui dit ensuite, à l'appel, si le modèle existe.
 */
final class OvhCatalog implements ModelCatalogInterface
{
    public function getModel(string $modelName): Model
    {
        return KnownModel::EMBEDDING === KnownModels::find($modelName)?->kind
            ? new EmbeddingsModel($modelName, Capability::cases())
            : new CompletionsModel($modelName, Capability::cases());
    }

    public function getModels(): array
    {
        return [];
    }
}
