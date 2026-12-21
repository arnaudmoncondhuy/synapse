<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une preuve qu'un verdict cite, telle que le modèle l'a donnée : sa sorte, la source qu'elle
 * désigne et, au besoin, le texte qu'elle recopie. Elle ne devient une preuve qu'une fois
 * revérifiée à sa source par l'application ({@see EvidenceResolver}).
 */
final readonly class EvidenceReference
{
    public function __construct(
        public string $kind,
        public ?string $source = null,
        public ?string $text = null,
    ) {
    }
}
