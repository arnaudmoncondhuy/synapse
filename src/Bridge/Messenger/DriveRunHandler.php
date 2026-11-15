<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Authorization\CallsNoUseCase;
use ArnaudMoncondhuy\Synapse\Engine\Synapse;

/**
 * Mène un travail sorti de la file.
 *
 * Un travail déjà fini, ou qu'un autre programme mène, ne fait rien : le même message peut donc
 * être remis deux fois sans dommage.
 */
#[CallsNoUseCase('mène un travail déjà accepté : ses droits sont jugés pour son acteur, avant chaque outil')]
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
