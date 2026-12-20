<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les passages des tâches horloge déclarées que le paquet fait passer. Une tâche ne passe qu'une
 * fois par heure prévue : le premier qui la prend la garde ({@see claim()}).
 */
interface TaskPasses
{
    /**
     * Prend la tâche pour cette heure prévue.
     *
     * @return bool vrai pour le seul passage qui la prend
     */
    public function claim(string $task, \DateTimeImmutable $slot, \DateTimeImmutable $at): bool;

    public function finish(string $task, \DateTimeImmutable $slot, bool $succeeded): void;

    /**
     * Le dernier passage de la tâche, ou nul quand le paquet ne l'a jamais fait passer.
     */
    public function last(string $task): ?TaskPass;
}
