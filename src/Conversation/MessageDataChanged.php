<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationMessage;

/**
 * Les données jointes à un message viennent de changer ({@see Chat::changeData()}).
 */
final readonly class MessageDataChanged
{
    /**
     * @param ConversationMessage $message  le message avec ses données nouvelles, sans le contenu de ses pièces jointes
     * @param array<mixed>        $previous les données qu'il portait avant
     */
    public function __construct(
        public Conversation $conversation,
        public ConversationMessage $message,
        public array $previous,
    ) {
    }
}
