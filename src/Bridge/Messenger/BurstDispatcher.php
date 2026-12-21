<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Synapse\Bursts;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Envoie un message qui ne sera traité qu'une fois après une rafale : chaque envoi attend
 * `$seconds`, et seul le dernier d'une même clé passe ({@see BurstMiddleware}, à ajouter au bus).
 * Le message doit aller vers un transport asynchrone qui sait attendre.
 */
final readonly class BurstDispatcher
{
    public function __construct(
        private MessageBusInterface $bus,
        private Bursts $bursts,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string   $key     ce qui est à refaire : deux messages de même clé font le même travail
     * @param int      $seconds le calme qu'il faut avant de faire le travail
     * @param int|null $longest le plus de secondes qu'une rafale fait attendre le travail ; nul, sans fin
     */
    public function dispatch(object $message, string $key, int $seconds, ?int $longest = null): Envelope
    {
        $ticket = $this->bursts->note($key, $this->clock->now());

        return $this->bus->dispatch($message, [new DelayStamp(max(0, $seconds) * 1000), new BurstStamp($key, $ticket, $longest)]);
    }
}
