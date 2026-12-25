<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Origins;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Nomme le travail d'une page : ce qu'elle appelle a pour origine le nom de sa route. Le travail
 * reste ouvert jusqu'à la fin de l'envoi, pour qu'une réponse qui s'écrit au fil de l'eau garde
 * son origine.
 */
final class OriginOfRequests implements ResetInterface
{
    /** Après le routeur, qui pose le nom de la route. */
    public const int PRIORITY = 24;

    private bool $opened = false;

    public function __construct(
        private readonly Origins $origins,
    ) {
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $this->opened) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');
        $this->opened = \is_string($route) && $this->origins->enter($route);
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if ($this->opened) {
            $this->opened = false;
            $this->origins->leave();
        }
    }

    public function reset(): void
    {
        $this->opened = false;
    }
}
