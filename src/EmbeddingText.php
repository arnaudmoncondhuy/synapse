<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un texte dont on veut l'empreinte, avec le titre du document dont il est tiré, quand il en a un.
 */
final readonly class EmbeddingText
{
    public function __construct(
        public string $text,
        public ?string $title = null,
    ) {
        if ('' === trim($text)) {
            throw new \InvalidArgumentException('Un texte dont on veut l\'empreinte ne peut pas être vide.');
        }
    }
}
