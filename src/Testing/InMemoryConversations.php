<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;

/**
 * Des conversations gardées en mémoire, pour les tests d'une application.
 */
final class InMemoryConversations implements Conversations
{
    /** @var array<string, Conversation> */
    private array $conversations = [];

    /** @var array<string, array<int, ConversationMessage>> */
    private array $messages = [];

    public function add(Conversation $conversation): void
    {
        $this->conversations[$conversation->id] = $conversation;
        $this->messages[$conversation->id] = [];
    }

    public function update(Conversation $conversation): void
    {
        if (isset($this->conversations[$conversation->id])) {
            $this->conversations[$conversation->id] = $conversation;
        }
    }

    public function find(string $id): ?Conversation
    {
        return $this->conversations[$id] ?? null;
    }

    public function latest(?string $account, ?string $subject = null, int $limit = 50): array
    {
        $found = array_filter($this->conversations, static fn (Conversation $conversation): bool => $conversation->account === $account && null === $conversation->trashedAt && (null === $subject || $conversation->subject === $subject));
        usort($found, static fn (Conversation $a, Conversation $b): int => [$b->lastActiveAt, $b->id] <=> [$a->lastActiveAt, $a->id]);

        return \array_slice($found, 0, $limit);
    }

    public function messages(string $conversation, int $from = 0): array
    {
        $messages = array_filter($this->messages[$conversation] ?? [], static fn (ConversationMessage $message): bool => $message->position >= $from);
        ksort($messages);

        return array_values($messages);
    }

    public function replaceFrom(string $conversation, int $position, array $messages): void
    {
        $kept = array_filter($this->messages[$conversation] ?? [], static fn (ConversationMessage $message): bool => $message->position < $position);

        foreach ($messages as $message) {
            $kept[$message->position] = $message;
        }

        $this->messages[$conversation] = $kept;
    }

    public function remove(string $conversation): void
    {
        unset($this->conversations[$conversation], $this->messages[$conversation]);
    }
}
