<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\FactMemories;
use ArnaudMoncondhuy\Synapse\Facts;
use ArnaudMoncondhuy\Synapse\Memories;
use ArnaudMoncondhuy\Synapse\Memory;

/**
 * Des notes de l'assistant gardées en mémoire, pour les tests d'une application : la mémoire
 * simple posée sur des faits en mémoire, comme celle du paquet l'est sur sa table. Oublier une
 * note la ferme sans l'effacer ; les faits restent lisibles ({@see facts()}).
 */
final readonly class InMemoryMemories implements Memories
{
    private FactMemories $memories;

    public function __construct(
        private Facts $facts = new InMemoryFacts(),
    ) {
        $this->memories = new FactMemories($this->facts);
    }

    public function facts(): Facts
    {
        return $this->facts;
    }

    public function add(Memory $memory): void
    {
        $this->memories->add($memory);
    }

    public function recall(?string $account, ?string $subject, int $limit = Memory::RECALLED): array
    {
        return $this->memories->recall($account, $subject, $limit);
    }

    public function of(string $account): array
    {
        return $this->memories->of($account);
    }

    public function forget(string $id, string $account): bool
    {
        return $this->memories->forget($id, $account);
    }
}
