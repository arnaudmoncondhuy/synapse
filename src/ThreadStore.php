<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où vivent les fils, leurs travaux et leurs lignes.
 *
 * Une ligne ne se réécrit ni ne se supprime : le magasin n'offre que l'ajout.
 */
interface ThreadStore
{
    public function openThread(Thread $thread): void;

    public function thread(string $id): ?Thread;

    /**
     * Enregistre un travail, qu'il soit nouveau ou déjà connu.
     */
    public function saveRun(Run $run): void;

    public function run(string $id): ?Run;

    /**
     * Le travail le plus récent d'un fil.
     */
    public function lastRun(string $threadId): ?Run;

    /**
     * Ajoute une ligne au bout du fil et la rend, avec son rang.
     *
     * @param array<string, mixed> $payload
     */
    public function append(string $threadId, string $runId, EntryKind $kind, array $payload): Entry;

    /**
     * Les lignes d'un fil, dans l'ordre où elles ont été écrites.
     *
     * @return list<Entry>
     */
    public function entries(string $threadId): array;
}
