<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où l'application range les images que l'IA dessine, pour que la fenêtre de discussion les
 * montre.
 */
interface ImageStore
{
    /**
     * Range une image, et rend l'adresse où la personne de la conversation la voit : une adresse
     * du site même, qui commence par une barre, ou une adresse en https. L'application sert
     * l'image à cette seule personne. Une autre valeur se range sans que la fenêtre la montre.
     */
    public function keep(string $bytes, string $mimeType, string $prompt): string;
}
