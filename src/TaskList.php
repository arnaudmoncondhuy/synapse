<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les tâches que l'application déclare. Un service qui l'implémente se range seul ; plusieurs
 * s'additionnent.
 */
interface TaskList
{
    /**
     * @return iterable<Task>
     */
    public function tasks(): iterable;
}
