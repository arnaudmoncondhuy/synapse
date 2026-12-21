<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Synapse\AnswerQueue;
use ArnaudMoncondhuy\Synapse\AnswerRequest;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * La file des réponses sur Symfony Messenger : chaque réponse confiée part en
 * {@see AnswerInBackground} sur le bus, et le worker qui la reçoit la donne.
 */
final readonly class MessengerAnswerQueue implements AnswerQueue
{
    public function __construct(
        private MessageBusInterface $bus,
    ) {
    }

    public function queue(AnswerRequest $request): void
    {
        $this->bus->dispatch(new AnswerInBackground($request));
    }
}
