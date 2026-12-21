<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationMessage;

/**
 * Des messages se sont effacés d'un fil : celui qu'on a demandé d'effacer ({@see Chat::forget()}),
 * avec les appels d'outils de sa réponse, ou ce qui suivait le message auquel une réponse se refait
 * ({@see Chat::retry()}). L'événement part une fois l'effacement fait, pour que l'application range
 * ce qui dépend d'eux.
 */
final readonly class MessagesForgotten
{
    /**
     * @param list<ConversationMessage> $messages les messages effacés, dans l'ordre du fil, sans le contenu de leurs pièces jointes
     */
    public function __construct(
        public Conversation $conversation,
        public array $messages,
    ) {
    }

    /**
     * L'identifiant des messages effacés.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        return array_map(static fn (ConversationMessage $message): string => $message->id, $this->messages);
    }
}
