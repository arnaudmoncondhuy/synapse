<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où vivent les fils, leurs travaux et leurs lignes.
 *
 * Une ligne ne se réécrit ni ne se supprime : le magasin n'offre que l'ajout. Un travail en
 * cours appartient au programme qui l'a pris en charge, le temps d'un bail : lui seul peut
 * l'enregistrer et écrire ses lignes, et un autre ne le reprend qu'une fois le bail échu.
 */
interface ThreadStore
{
    public function openThread(Thread $thread): void;

    public function thread(string $id): ?Thread;

    /**
     * Enregistre un travail qui n'a pas encore été pris en charge.
     *
     * @throws RunAlreadyStarted quand un travail du même agent porte déjà la même clé
     */
    public function createRun(Run $run): void;

    public function run(string $id): ?Run;

    /**
     * Le travail le plus récent d'un fil.
     */
    public function lastRun(string $threadId): ?Run;

    /**
     * Le travail qu'un agent a déjà lancé sous cette clé.
     */
    public function runByKey(string $agent, string $key): ?Run;

    /**
     * Prend en charge un travail, pour ce jeton et jusqu'à cette heure.
     *
     * Ne réussit que pour un travail qui attend d'être mené, ou dont le bail est échu : le
     * programme qui le menait a disparu, et le travail compte une reprise de plus. Le travail est
     * rendu « en cours ». Un seul de deux programmes qui tentent en même temps l'obtient.
     *
     * @return ?Run le travail pris en charge, ou rien s'il n'est pas à prendre
     */
    public function claim(string $runId, string $token, \DateTimeImmutable $now, \DateTimeImmutable $until): ?Run;

    /**
     * Prend en charge un travail qui attend une décision, le temps de la rendre.
     *
     * Le travail est rendu « en cours », son attente ajoutée au temps attendu. Une seule de deux
     * décisions rendues en même temps l'obtient.
     *
     * @return ?Run le travail pris en charge, ou rien s'il n'attend pas de décision
     */
    public function claimWaiting(string $runId, string $token, \DateTimeImmutable $now, \DateTimeImmutable $until): ?Run;

    /**
     * Enregistre l'avancée d'un travail et prolonge son bail.
     *
     * @throws LeaseLost quand un autre programme a repris le travail
     */
    public function keep(Run $run, string $token, \DateTimeImmutable $until): void;

    /**
     * Enregistre l'état de fin d'un travail et rend son bail.
     *
     * @throws LeaseLost quand un autre programme a repris le travail
     */
    public function release(Run $run, string $token): void;

    /**
     * Les travaux en cours dont le bail est échu : leur programme a disparu.
     *
     * @return list<string> leurs identifiants, du plus ancien au plus récent
     */
    public function abandoned(\DateTimeImmutable $now, int $limit): array;

    /**
     * Les travaux qui attendent une décision dont l'échéance est passée.
     *
     * @return list<string> leurs identifiants, du plus ancien au plus récent
     */
    public function overdue(\DateTimeImmutable $now, int $limit): array;

    /**
     * Ce qu'un agent a lancé et dépensé depuis une heure donnée.
     *
     * @return array{runs: int, costMicros: int}
     */
    public function spending(string $agent, \DateTimeImmutable $since): array;

    /**
     * Ajoute une ligne au bout du fil et la rend, avec son rang.
     *
     * @param array<string, mixed> $payload
     * @param ?string              $token   le jeton du bail, quand le travail est pris en charge
     *
     * @throws LeaseLost quand le jeton n'est plus celui du bail
     */
    public function append(string $threadId, string $runId, EntryKind $kind, array $payload, ?string $token = null): Entry;

    /**
     * Les lignes d'un fil, dans l'ordre où elles ont été écrites.
     *
     * @param int $after le rang après lequel lire : zéro pour tout le fil
     *
     * @return list<Entry>
     */
    public function entries(string $threadId, int $after = 0): array;

    /**
     * Exécute plusieurs écritures d'un bloc : toutes, ou aucune.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function transactional(\Closure $work): mixed;
}
