<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Symfony\AI\Platform\Message\Content\ContentInterface;

/**
 * Ce qu'un outil répond quand il remet des fichiers sous les yeux du modèle : un texte, et les
 * fichiers qui l'accompagnent.
 *
 * La réponse de l'outil part au modèle avec ses fichiers, pour la suite de la réponse seulement :
 * le fil n'en garde que le texte.
 */
final readonly class ToolFiles
{
    /**
     * @param list<ContentInterface> $files
     */
    public function __construct(
        public string $text,
        public array $files,
    ) {
    }
}
