<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversation\MessageCodec;
use ArnaudMoncondhuy\Synapse\Conversation\PausedAnswer;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\MessageRole;

/**
 * Ce que la page montre d'une discussion, pour la personne qui la regarde.
 *
 * Un fil qui n'est pas à elle, ou pas sur ce sujet, n'existe pas pour elle : il n'est ni montré
 * ni distingué d'un fil inconnu.
 */
final readonly class ChatScreen
{
    public const int LISTED = 50;

    public function __construct(
        private Chat $chat,
        private ChatSetup $setup,
        private Markdown $markdown,
    ) {
    }

    /**
     * @param string|null $conversation le fil à montrer ; nul pour le plus récent du sujet
     * @param bool        $fresh        une discussion pas encore commencée, quel que soit le fil le plus récent
     *
     * @return ChatView|null nul quand la personne ne peut pas parler de ce sujet
     */
    public function view(?string $subject, ?string $conversation = null, bool $fresh = false): ?ChatView
    {
        if (!$this->setup->allows($subject)) {
            return null;
        }

        $conversations = $this->chat->latest($this->setup->account(), $subject, self::LISTED);
        $shown = match (true) {
            $fresh => null,
            null !== $conversation => $this->find($conversation, $subject),
            default => $conversations[0] ?? null,
        };

        return new ChatView(
            $subject,
            $shown,
            $conversations,
            null === $shown ? [] : $this->bubbles($shown),
            null === $shown || null === $shown->paused ? [] : PausedAnswer::pending($shown->paused),
        );
    }

    /**
     * Le fil, s'il est à la personne, sur ce sujet, et hors de la corbeille.
     */
    public function find(string $id, ?string $subject): ?Conversation
    {
        $conversation = $this->chat->find($id, $this->setup->account());

        return null === $conversation || null !== $conversation->trashedAt || $conversation->subject !== $subject || !$this->setup->allows($conversation->subject) ? null : $conversation;
    }

    /**
     * Le fil, s'il est à la personne et qu'elle peut toujours parler de son sujet.
     */
    public function owned(string $id): ?Conversation
    {
        $conversation = $this->chat->find($id, $this->setup->account());

        return null === $conversation || !$this->setup->allows($conversation->subject) ? null : $conversation;
    }

    /**
     * Une pièce jointe d'un fil de la personne, hors de la corbeille.
     */
    public function attachment(string $conversation, string $message, int $place): ?ConversationAttachment
    {
        $owned = $this->owned($conversation);

        return null === $owned || null !== $owned->trashedAt ? null : $this->chat->attachment($owned, $message, $place);
    }

    /**
     * La réponse mise en forme, telle que la page la montre une fois arrivée.
     */
    public function answerHtml(string $text): string
    {
        return $this->markdown->html($text);
    }

    /**
     * @return list<Bubble>
     */
    private function bubbles(Conversation $conversation): array
    {
        $bubbles = [];

        foreach ($this->chat->messages($conversation, false) as $message) {
            if (MessageRole::Tool === $message->role) {
                continue;
            }

            $text = MessageCodec::readable($message->role, $message->content);
            $files = array_map(static fn (array $file): BubbleFile => new BubbleFile($file['name'], $conversation->id, $message->id, $file['place'], str_starts_with($file['format'], 'image/')), MessageCodec::attachments($message->role, $message->content));

            if ('' === trim($text) && [] === $files) {
                continue;
            }

            $bubbles[] = MessageRole::User === $message->role
                ? new Bubble(Bubble::MINE, htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE), $files, $message->createdAt)
                : new Bubble(Bubble::THEIRS, $this->markdown->html($text), [], $message->createdAt);
        }

        return $bubbles;
    }
}
