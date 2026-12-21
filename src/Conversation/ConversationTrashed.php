<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation;

/**
 * Un fil vient de partir à la corbeille ({@see Chat::trash()}) : ce qu'il dit ne devrait plus se
 * relire ailleurs que dans la corbeille.
 */
final readonly class ConversationTrashed
{
    /**
     * @param Conversation $conversation le fil, tel qu'il est à la corbeille
     */
    public function __construct(
        public Conversation $conversation,
    ) {
    }
}
