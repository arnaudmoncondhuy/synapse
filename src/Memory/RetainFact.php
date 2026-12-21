<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\EvidenceReference;
use ArnaudMoncondhuy\Synapse\FactCertainty;

/**
 * Un fait neuf que le verdict propose, avec les preuves qu'il cite.
 */
final readonly class RetainFact
{
    /**
     * @param list<EvidenceReference> $proofs
     */
    public function __construct(
        public string $statement,
        public string $reasoning,
        public FactCertainty $certainty,
        public array $proofs,
        public ?string $topic = null,
    ) {
    }
}
