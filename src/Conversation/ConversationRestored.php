<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation;

/**
 * Un fil vient de revenir de la corbeille ({@see Chat::restore()}).
 */
final readonly class ConversationRestored
{
    /**
     * @param Conversation $conversation le fil, tel qu'il est revenu
     */
    public function __construct(
        public Conversation $conversation,
    ) {
    }
}
