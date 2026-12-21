<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemorySources;

/**
 * La mémoire d'une application qui n'y range que les faits du paquet : une seule sorte, que tout
 * le monde lit pour son propre compte, et que le paquet revérifie lui-même.
 */
final readonly class FactSources implements MemorySources
{
    public function __construct(
        private string $label = 'fait',
    ) {
    }

    public function labels(): array
    {
        return [MemoryChunk::FACT => $this->label];
    }

    public function readable(string $source): bool
    {
        return MemoryChunk::FACT === $source;
    }

    public function shown(string $account, string $source, array $ids): array
    {
        return MemoryChunk::FACT === $source ? $ids : [];
    }

    public function outside(string $source): bool
    {
        return false;
    }
}
