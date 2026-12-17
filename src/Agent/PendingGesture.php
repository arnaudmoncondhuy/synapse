<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Symfony\AI\Platform\Result\ToolCall;

/**
 * Un geste que le modèle a demandé et qui attend l'accord de la personne.
 */
final readonly class PendingGesture
{
    public function __construct(
        public ToolCall $call,
        public string $description,
    ) {
    }

    public function id(): string
    {
        return $this->call->getId();
    }
}
