<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Synapse\AnswerRequest;

/**
 * Le message qui porte une réponse à faire dans un worker. L'application l'envoie sur un
 * transport asynchrone (`framework.messenger.routing`) ; il ne porte que l'identifiant du fil et la
 * façon de répondre.
 */
final readonly class AnswerInBackground
{
    public function __construct(
        public AnswerRequest $request,
    ) {
    }
}
