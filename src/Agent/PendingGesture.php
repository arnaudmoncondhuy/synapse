<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Symfony\AI\Platform\Result\ToolCall;

/**
 * Un geste que le modèle a demandé et qui attend l'accord de la personne : l'appel, ce qu'il fait
 * en mots simples, le nom de l'outil, et pourquoi l'accord est demandé.
 */
final readonly class PendingGesture
{
    /** Le nom de l'outil appelé, tel que le modèle le voit. */
    public string $tool;

    public function __construct(
        public ToolCall $call,
        public string $description,
        public GestureReason $reason = GestureReason::Gesture,
    ) {
        $this->tool = $call->getName();
    }

    public function id(): string
    {
        return $this->call->getId();
    }
}
