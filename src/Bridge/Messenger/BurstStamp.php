<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Le ticket d'un message dans une rafale : {@see BurstMiddleware} ne laisse passer que le dernier.
 */
final readonly class BurstStamp implements StampInterface
{
    /**
     * @param int|null $longest le plus de secondes qu'une rafale fait attendre le travail ; nul, sans fin
     */
    public function __construct(
        public string $key,
        public string $ticket,
        public ?int $longest = null,
    ) {
    }
}
