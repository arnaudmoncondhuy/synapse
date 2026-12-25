<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Ce qui a envoyé le message : le nom du travail en cours au moment de l'envoi. Il voyage avec le
 * message jusqu'au worker, pour que le journal sache ce qui a lancé ce qui en sort.
 */
final readonly class OriginStamp implements StampInterface
{
    public function __construct(
        public string $parent,
    ) {
    }
}
