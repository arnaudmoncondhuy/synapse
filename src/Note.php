<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un agent a noté pour s'en souvenir d'une fois sur l'autre.
 *
 * La ligne de présentation est ce que l'agent relit au début de chaque demande ; le texte, il
 * ne le lit qu'en ouvrant la note.
 */
final readonly class Note
{
    public function __construct(
        public string $name,
        public string $summary,
        public string $text,
        public \DateTimeImmutable $writtenAt,
    ) {
    }
}
