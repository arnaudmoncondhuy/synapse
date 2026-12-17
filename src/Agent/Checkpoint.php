<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Symfony\AI\Platform\Message\MessageBag;

/**
 * La conversation telle qu'elle est en cours de réponse : après chaque tour d'outils, et une fois
 * les gestes en attente faits ou refusés. Ce qui garde la conversation l'écrit aussitôt : ce que
 * les outils ont fait reste su, même si la suite de la réponse échoue, et un geste fait ne peut plus
 * être accepté une seconde fois.
 */
final readonly class Checkpoint
{
    public function __construct(
        public MessageBag $messages,
    ) {
    }
}
