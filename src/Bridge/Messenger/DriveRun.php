<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

/**
 * La demande de mener un travail, telle qu'elle voyage dans la file : son seul identifiant.
 */
final readonly class DriveRun
{
    public function __construct(
        public string $runId,
    ) {
    }
}
