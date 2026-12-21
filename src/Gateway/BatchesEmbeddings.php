<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

/**
 * Une plateforme qui dit combien de textes un de ses modèles d'empreintes accepte en un appel : la
 * porte découpe au-delà. Une plateforme qui ne le dit pas en reçoit {@see Gateway::EMBEDDING_BATCH}.
 */
interface BatchesEmbeddings
{
    /**
     * @return positive-int
     */
    public function embeddingBatch(string $model): int;
}
