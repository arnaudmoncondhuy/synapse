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

    /**
     * Les passages d'une personne depuis ce moment, d'un réveil ou de tous, les plus récents d'abord.
     *
     * @return list<Initiative>
     */
    public function since(string $account, \DateTimeImmutable $since, ?string $wake = null): array;

    /**
     * Le dernier passage d'un réveil pour une personne où l'assistant a regardé la situation
     * ({@see Initiative::looked()}).
     */
    public function lastLooked(string $wake, string $account): ?Initiative;

    /**
     * Le dernier passage d'un réveil pour une personne qui garde l'empreinte d'une situation.
     */
    public function lastSeen(string $wake, string $account): ?Initiative;
}
