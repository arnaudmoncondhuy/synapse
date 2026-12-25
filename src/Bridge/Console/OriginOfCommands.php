<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Origins;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;

/**
 * Nomme le travail d'une commande : ce qu'elle appelle a pour origine son nom, tel que la crontab
 * l'écrit (`app:notes:lire`). Les messages qu'un worker reçoit prennent ensuite leur propre nom
 * ({@see \ArnaudMoncondhuy\Synapse\Bridge\Messenger\OriginMiddleware}).
 */
final class OriginOfCommands
{
    /** @var list<bool> pour chaque commande ouverte, si elle a ouvert un travail */
    private array $opened = [];

    public function __construct(
        private readonly Origins $origins,
    ) {
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $this->opened[] = $this->origins->enter((string) $event->getCommand()?->getName());
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        if (true === array_pop($this->opened)) {
            $this->origins->leave();
        }
    }
}
