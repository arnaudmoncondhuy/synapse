<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

/**
 * Un fait que le verdict range sous un sujet, sans rien changer de ce qu'il dit.
 */
final readonly class FileFact
{
    public function __construct(
        public string $id,
        public string $topic,
    ) {
    }
}
