<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Synapse\Engine\Synapse;

/**
 * Mène un travail sorti de la file.
 *
 * Un travail déjà fini, ou qu'un autre programme mène, ne fait rien : le même message peut donc
 * être remis deux fois sans dommage.
 */
final readonly class DriveRunHandler
{
    public function __construct(
        private Synapse $synapse,
    ) {
    }

    public function __invoke(DriveRun $message): void
    {
        $this->synapse->drive($message->runId);
    }
}
