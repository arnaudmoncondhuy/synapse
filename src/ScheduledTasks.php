<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * L'endroit où se gardent les tâches que l'assistant a posées.
 *
 * Prendre une tâche pour un passage ({@see claim()}) est le verrou : de deux passages qui se
 * chevauchent, un seul la prend, et elle ne part jamais en double.
 */
interface ScheduledTasks
{
    public function add(ScheduledTask $task): void;

    public function find(string $id): ?ScheduledTask;

    /**
     * Les tâches en cours dont l'heure est venue, la plus en retard d'abord.
     *
     * @return list<ScheduledTask>
     */
    public function due(\DateTimeImmutable $now, int $limit = 50): array;

    /**
     * Prend la tâche pour le passage prévu à `$due` : son prochain passage devient `$next`, ou
     * elle est faite quand il n'y en a plus. Ne réussit qu'une fois par passage prévu, et jamais
     * pour une tâche arrêtée entre-temps.
     *
     * @return bool vrai pour le seul passage qui la prend
     */
    public function claim(string $id, \DateTimeImmutable $due, ?\DateTimeImmutable $next, \DateTimeImmutable $now): bool;

    /**
     * Retient comment s'est fini son dernier passage.
     */
    public function finish(string $id, InitiativeOutcome $outcome): void;

    /**
     * Arrête une tâche en cours.
     *
     * @param string|null $account le compte à qui elle doit être, pour qu'une personne n'arrête que les siennes ; nul pour l'admin
     *
     * @return bool faux quand elle n'était pas en cours, ou pas à ce compte
     */
    public function stop(string $id, string $by, \DateTimeImmutable $at, ?string $account = null): bool;

    /**
     * Les tâches de toutes les personnes : celles en cours d'abord, par prochain passage, puis les
     * autres, les plus récentes d'abord.
     *
     * @return list<ScheduledTask>
     */
    public function latest(int $limit = 100): array;

    /**
     * Les tâches d'une personne, rangées comme {@see latest()}.
     *
     * @return list<ScheduledTask>
     */
    public function of(string $account, int $limit = 100): array;

    /**
     * Combien de tâches d'une personne sont en cours.
     */
    public function activeCount(string $account): int;

    /**
     * Combien de tâches une personne a posées depuis ce moment, arrêtées ou non.
     */
    public function postedSince(string $account, \DateTimeImmutable $since): int;
}
