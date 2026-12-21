<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Synapse\Bursts;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Ne laisse traiter que le dernier message d'une rafale ({@see BurstStamp}) : un message reçu d'un
 * transport dont une demande plus récente existe s'écarte sans rien faire, et sans erreur. Un
 * message qui revient après un échec passe toujours : il a déjà eu son tour. Un message traité dès
 * l'envoi, sans transport, ferme sa rafale.
 *
 * L'application l'ajoute à son bus (`framework.messenger.buses.<bus>.middleware`).
 */
final readonly class BurstMiddleware implements MiddlewareInterface
{
    public function __construct(
        private Bursts $bursts,
        private ClockInterface $clock,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $burst = $envelope->last(BurstStamp::class);

        if (!$burst instanceof BurstStamp || null !== $envelope->last(RedeliveryStamp::class)) {
            return $stack->next()->handle($envelope, $stack);
        }

        if (null !== $envelope->last(ReceivedStamp::class)) {
            return $this->bursts->pass($burst->key, $burst->ticket, $this->clock->now(), $burst->longest)
                ? $stack->next()->handle($envelope, $stack)
                : $envelope;
        }

        $envelope = $stack->next()->handle($envelope, $stack);

        if (null !== $envelope->last(HandledStamp::class)) {
            $this->bursts->pass($burst->key, $burst->ticket, $this->clock->now(), $burst->longest);
        }

        return $envelope;
    }
}
