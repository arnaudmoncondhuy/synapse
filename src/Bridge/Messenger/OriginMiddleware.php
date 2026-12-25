<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Synapse\Origins;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Nomme le travail d'un message : tant qu'il se traite, ce qui en sort a pour origine la classe du
 * message, et pour parent ce qui l'a envoyé. Un message envoyé pendant un travail porte le nom de
 * ce travail ({@see OriginStamp}) jusqu'au worker qui le reçoit.
 *
 * L'application l'ajoute à son bus (`framework.messenger.buses.<bus>.middleware`).
 */
final readonly class OriginMiddleware implements MiddlewareInterface
{
    public function __construct(
        private Origins $origins,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $received = null !== $envelope->last(ReceivedStamp::class);
        $current = $this->origins->current();

        if (!$received && null !== $current && null === $envelope->last(OriginStamp::class)) {
            $envelope = $envelope->with(new OriginStamp($current->name));
        }

        $stamp = $envelope->last(OriginStamp::class);
        $entered = $this->origins->enter($envelope->getMessage()::class, parent: $stamp instanceof OriginStamp ? $stamp->parent : null, received: $received);

        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            if ($entered) {
                $this->origins->leave();
            }
        }
    }
}
