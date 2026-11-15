<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Synapse\RunQueue;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * La file des travaux, tenue par Symfony Messenger.
 *
 * L'application route {@see DriveRun} vers le transport de son choix : sans routage, le travail
 * serait mené sur place, dans le programme qui l'a confié.
 */
final readonly class MessengerRunQueue implements RunQueue
{
    public function __construct(
        private MessageBusInterface $bus,
    ) {
    }

    public function push(string $runId): void
    {
        $this->bus->dispatch(new DriveRun($runId));
    }
}
