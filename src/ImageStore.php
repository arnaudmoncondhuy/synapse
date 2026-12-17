<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où l'application range les images que l'IA dessine, pour les montrer.
 */
interface ImageStore
{
    /**
     * Range une image, et rend de quoi la retrouver : une adresse, un identifiant.
     */
    public function keep(string $bytes, string $mimeType, string $prompt): string;
}
