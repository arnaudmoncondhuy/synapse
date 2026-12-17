<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Un morceau du texte de la réponse, dans l'ordre où il arrive.
 */
final readonly class Text
{
    public function __construct(
        public string $text,
    ) {
    }
}
