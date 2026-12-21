<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

/**
 * Des faits qui se recouvrent, que le verdict réunit en un seul, avec la phrase commune.
 */
final readonly class MergeFacts
{
    /**
     * @param list<string> $ids
     */
    public function __construct(
        public array $ids,
        public string $statement,
        public string $why,
        public ?string $reasoning = null,
        public ?string $topic = null,
    ) {
    }
}
