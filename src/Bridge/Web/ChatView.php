<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\Conversation;

/**
 * Tout ce qu'une fenêtre de discussion montre, prêt pour les éléments qui la dessinent.
 *
 * Un fil absent est une discussion qui n'a pas commencé : le premier message l'ouvrira.
 */
final readonly class ChatView
{
    /**
     * @param list<Conversation>   $conversations les fils du compte sur ce sujet, le plus récent d'abord
     * @param list<Bubble>         $bubbles
     * @param list<PendingGesture> $pending       les gestes qui attendent l'accord de la personne
     * @param bool                 $more          d'autres fils que ceux de la liste attendent sur la page de tous les fils
     */
    public function __construct(
        public ?string $subject,
        public ?Conversation $conversation,
        public array $conversations,
        public array $bubbles,
        public array $pending,
        public bool $more = false,
    ) {
    }

    /**
     * Ce que l'assistant était en train de faire quand la page a été servie, ou nul.
     */
    public function doing(): ?string
    {
        return $this->conversation?->doing;
    }

    public function title(): string
    {
        return null === $this->conversation ? '' : $this->conversation->title;
    }
}
