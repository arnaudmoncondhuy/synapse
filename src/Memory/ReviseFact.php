<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\EvidenceReference;
use ArnaudMoncondhuy\Synapse\FactCertainty;

/**
 * Un fait que le verdict revoit : une autre phrase, un autre raisonnement, une autre certitude,
 * d'autres preuves ; ce qu'il ne dit pas reste.
 */
final readonly class ReviseFact
{
    /**
     * @param list<EvidenceReference> $proofs des preuves de plus
     */
    public function __construct(
        public string $id,
        public ?string $statement = null,
        public ?string $reasoning = null,
        public ?FactCertainty $certainty = null,
        public array $proofs = [],
        public ?string $topic = null,
    ) {
    }
}
