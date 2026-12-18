<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le journal des initiatives : chaque passage d'un réveil, qu'il ait parlé ou non.
 */
interface Initiatives
{
    public function add(Initiative $initiative): void;

    /**
     * Le dernier passage d'un réveil pour une personne, quelle qu'en soit l'issue.
     */
    public function lastOf(string $wake, string $account): ?\DateTimeImmutable;

    /**
     * Les passages d'une personne, les plus récents d'abord.
     *
     * @return list<Initiative>
     */
    public function of(string $account, int $limit = 100): array;
}
