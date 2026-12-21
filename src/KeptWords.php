<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les mots que les réveils gardent pour plus tard. Un mot ne sonne qu'une fois : le prendre pour le
 * faire sonner, ou le faire tomber, ne réussit qu'à un seul, même quand deux passages s'y essaient
 * en même temps.
 */
interface KeptWords
{
    public function keep(KeptWord $word): void;

    /**
     * Les mots d'une personne qui attendent encore, les plus anciens d'abord.
     *
     * @return list<KeptWord>
     */
    public function waiting(string $account): array;

    /**
     * Les mots qui attendent et dont l'heure est venue, ou dont la journée est finie, pour toutes
     * les personnes.
     *
     * @return list<KeptWord>
     */
    public function due(\DateTimeImmutable $now): array;

    /**
     * Les mots d'une personne qui attendent son départ de ce lieu.
     *
     * @return list<KeptWord>
     */
    public function leaving(string $account, string $place): array;

    /**
     * Prend ce mot pour le faire sonner : vrai pour le seul qui le prend tant qu'il attend.
     */
    public function claim(string $id, \DateTimeImmutable $now): bool;

    /**
     * Le fait tomber, avec sa raison : vrai pour le seul qui le fait tant qu'il attend.
     */
    public function fall(string $id, \DateTimeImmutable $now, string $reason): bool;

    /**
     * Les mots gardés d'une personne depuis ce moment, les plus récents d'abord.
     *
     * @return list<KeptWord>
     */
    public function since(string $account, \DateTimeImmutable $since): array;
}
