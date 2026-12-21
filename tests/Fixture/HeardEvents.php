<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Conversation\ConversationRemoved;
use ArnaudMoncondhuy\Synapse\Conversation\ConversationRestored;
use ArnaudMoncondhuy\Synapse\Conversation\ConversationTrashed;
use ArnaudMoncondhuy\Synapse\Conversation\MessageDataChanged;
use ArnaudMoncondhuy\Synapse\Conversation\MessagesForgotten;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Ce qu'une application apprend de ses fils : chaque événement reçu, dans l'ordre. Branché sur le
 * répartiteur de Symfony, ou passé lui-même comme répartiteur.
 */
final class HeardEvents implements EventDispatcherInterface
{
    /** Les événements que les fils envoient. */
    public const array EVENTS = [MessagesForgotten::class, ConversationTrashed::class, ConversationRestored::class, ConversationRemoved::class, MessageDataChanged::class];

    /** @var list<object> */
    private array $heard = [];

    public function hear(object $event): void
    {
        $this->heard[] = $event;
    }

    /**
     * Les événements reçus jusqu'ici, dans l'ordre.
     *
     * @return list<object>
     */
    public function events(): array
    {
        return $this->heard;
    }

    public function dispatch(object $event): object
    {
        $this->hear($event);

        return $event;
    }

    /**
     * Le nom court de chaque événement reçu.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(static fn (object $event): string => new \ReflectionClass($event)->getShortName(), $this->heard);
    }
}
