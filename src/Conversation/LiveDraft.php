<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use Psr\Clock\ClockInterface;

/**
 * Le texte d'une réponse pendant qu'elle s'écrit hors de la requête, rangé sur le message de la
 * personne pour qui suit le fil. Il s'écrit en base quelques fois par seconde, pas à chaque
 * morceau. Sans message, rien ne se range.
 *
 * @internal
 */
final class LiveDraft
{
    /** Le temps, en secondes, entre deux écritures pendant que le texte arrive. */
    public const float EVERY = 0.4;

    private string $text = '';

    private string $kept = '';

    private ?float $keptAt = null;

    public function __construct(
        private readonly Conversations $conversations,
        private readonly ClockInterface $clock,
        private readonly string $conversation,
        private readonly ?string $message,
    ) {
    }

    public function add(string $piece): void
    {
        $this->text .= $piece;

        if (null === $this->keptAt || $this->now() - $this->keptAt >= self::EVERY) {
            $this->keep();
        }
    }

    /**
     * Range tout ce qui est écrit jusqu'ici.
     */
    public function keep(): void
    {
        if ($this->text === $this->kept) {
            return;
        }

        $this->mark($this->text);
        $this->kept = $this->text;
        $this->keptAt = $this->now();
    }

    /**
     * La réponse est dans le fil : ce qui s'en montrait en attendant s'en va.
     */
    public function erase(): void
    {
        $this->mark(null);
    }

    private function mark(?string $text): void
    {
        $message = $this->message;

        if (null !== $message) {
            $this->conversations->locked($this->conversation, fn (): bool => $this->conversations->annotate($message, [ConversationMessage::WRITING => $text]));
        }
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
