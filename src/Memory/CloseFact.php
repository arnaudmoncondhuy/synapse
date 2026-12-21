<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

/**
 * Un fait que le verdict retire, avec sa raison : il se ferme, il ne s'efface pas.
 */
final readonly class CloseFact
{
    public function __construct(
        public string $id,
        public string $why,
    ) {
    }
}
