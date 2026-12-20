<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * L'exécutant d'une tâche horloge déclarée, que `synapse:tasks:run` fait passer à son heure au lieu
 * d'une ligne de crontab. Un service qui l'implémente se range seul.
 *
 * Une tâche qui a un exécutant ne garde plus sa ligne de crontab : elle passerait deux fois.
 */
interface TaskRunner
{
    /**
     * Le nom de la tâche déclarée qu'il fait passer.
     */
    public function task(): string;

    /**
     * Fait passer la tâche pour cette heure, celle que son déclencheur donnait. Une exception
     * s'inscrit comme un échec, sans arrêter les autres tâches.
     */
    public function run(\DateTimeImmutable $slot): void;
}
