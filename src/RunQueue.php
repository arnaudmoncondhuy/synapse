<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La file où attend un travail qu'un autre programme mènera, sans personne devant l'écran.
 */
interface RunQueue
{
    public function push(string $runId): void;
}
