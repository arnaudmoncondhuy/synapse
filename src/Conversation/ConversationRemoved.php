<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationMessage;

/**
 * Un fil vient de s'effacer pour de bon, avec ses messages et leurs pièces jointes
 * ({@see Chat::remove()}). L'événement part une fois l'effacement fait.
 */
final readonly class ConversationRemoved
{
    /**
     * @param Conversation              $conversation le fil tel qu'il était
     * @param list<ConversationMessage> $messages     ses messages tels qu'ils étaient, sans le contenu de leurs pièces jointes
     */
    public function __construct(
        public Conversation $conversation,
        public array $messages,
    ) {
    }
}
