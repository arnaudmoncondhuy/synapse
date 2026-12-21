<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

/**
 * Ce qu'un passage du rangement de la mémoire a fait : les morceaux rangés ou refaits, ceux
 * oubliés, et les empreintes calculées.
 */
final readonly class IndexPass
{
    public function __construct(
        public int $kept,
        public int $forgotten,
        public int $sensed,
    ) {
    }
}
