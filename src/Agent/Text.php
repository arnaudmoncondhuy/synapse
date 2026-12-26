<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Un morceau du texte de la réponse, dans l'ordre où il arrive : il s'ajoute aux précédents, ou les
 * remplace tous.
 */
final readonly class Text
{
    /**
     * @param bool $fresh ce morceau remplace tout le texte donné avant lui : la réponse a recommencé, ou sa fin a changé ce qui la précède
     */
    public function __construct(
        public string $text,
        public bool $fresh = false,
    ) {
    }
}
