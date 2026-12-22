<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\MessageQuery;
use ArnaudMoncondhuy\Synapse\RecentMessages;

/**
 * Des conversations gardées en mémoire, pour les tests d'une application. Un morceau de texte s'y
 * cherche à la lettre près, comme LIKE en PostgreSQL.
 */
final class InMemoryConversations implements Conversations, RecentMessages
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

    public function locked(string $conversation, \Closure $change): mixed
    {
        $before = [$this->conversations, $this->messages];

        try {
            return $change();
        } catch (\Throwable $failure) {
            [$this->conversations, $this->messages] = $before;

            throw $failure;
        }
    }

    public function main(?string $account): ?Conversation
    {
        foreach ($this->conversations as $conversation) {
            if ($conversation->main && $conversation->account === $account && null === $conversation->trashedAt) {
                return $conversation;
            }
        }

        return null;
    }

    public function message(string $id): ?ConversationMessage
    {
        foreach ($this->messages as $messages) {
            foreach ($messages as $message) {
                if ($message->id === $id) {
                    return self::withoutFiles($message);
                }
            }
        }

        return null;
    }

    public function findMessages(?string $account, MessageQuery $query): array
    {
        $found = [];

        foreach ($this->conversations as $conversation) {
            if ($conversation->account !== $account) {
                continue;
            }

            foreach ($this->messages[$conversation->id] ?? [] as $message) {
                if ($query->matches($message, $conversation)) {
                    $found[] = self::withoutFiles($message);
                }
            }
        }

        return $query->ordered($found);
    }

    public function findConversations(?string $account, ConversationQuery $query): array
    {
        return $query->ordered(array_values(array_filter($this->conversations, fn (Conversation $conversation): bool => $conversation->account === $account && $query->matches($conversation) && $this->says($conversation, $query->words))));
    }

    public function replaceData(string $message, array $data): bool
    {
        foreach ($this->messages as $conversation => $messages) {
            foreach ($messages as $position => $kept) {
                if ($kept->id === $message) {
                    $this->messages[$conversation][$position] = $kept->withData($data);

                    return true;
                }
            }
        }

        return false;
    }

    public function annotate(string $message, array $marks): bool
    {
        foreach ($this->messages as $conversation => $messages) {
            foreach ($messages as $position => $kept) {
                if ($kept->id === $message) {
                    $this->messages[$conversation][$position] = $kept->withContent(array_filter($marks, static fn (mixed $mark): bool => null !== $mark) + array_diff_key($kept->content, $marks));

                    return true;
                }
            }
        }

        return false;
    }

    public function latest(?string $account, ?string $subject = null, int $limit = 50): array
    {
        $found = array_filter($this->conversations, static fn (Conversation $conversation): bool => $conversation->account === $account && null === $conversation->trashedAt && $conversation->subject === $subject);
        usort($found, static fn (Conversation $a, Conversation $b): int => [$b->lastActiveAt, $b->id] <=> [$a->lastActiveAt, $a->id]);

        return \array_slice($found, 0, $limit);
    }

    public function search(?string $account, ?string $subject, string $words, int $limit = 50, int $offset = 0, bool $trashed = false): array
    {
        $kept = array_filter($this->conversations, static fn (Conversation $conversation): bool => $conversation->account === $account && $trashed === (null !== $conversation->trashedAt) && $conversation->subject === $subject);
        usort($kept, static fn (Conversation $a, Conversation $b): int => [$b->lastActiveAt, $b->id] <=> [$a->lastActiveAt, $a->id]);
        $found = array_filter($kept, fn (Conversation $conversation): bool => $this->says($conversation, $words));

        return \array_slice(array_values($found), $offset, $limit);
    }

    /**
     * Si le titre du fil ou l'un de ses messages contient ces mots.
     */
    private function says(Conversation $conversation, string $words): bool
    {
        $words = mb_strtolower(trim($words));

        return '' === $words
            || str_contains(mb_strtolower($conversation->title), $words)
            || [] !== array_filter($this->messages[$conversation->id] ?? [], static fn (ConversationMessage $message): bool => str_contains(mb_strtolower((string) json_encode($message->withData([])->content, \JSON_UNESCAPED_UNICODE)), $words));
    }

    public function messages(string $conversation, int $from = 0, bool $files = true): array
    {
        $messages = array_filter($this->messages[$conversation] ?? [], static fn (ConversationMessage $message): bool => $message->position >= $from);
        ksort($messages);

        return array_values($files ? $messages : array_map(self::withoutFiles(...), $messages));
    }

    public function lastMessages(string $conversation, int $limit): array
    {
        return \array_slice($this->messages($conversation, 0, false), -$limit);
    }

    public function attachment(string $conversation, string $message, int $place): ?ConversationAttachment
    {
        foreach ($this->messages[$conversation] ?? [] as $kept) {
            $part = $kept->id === $message ? (ConversationMessage::VOICE === $place ? $kept->voice() : ($kept->files()[$place] ?? null)) : null;

            if (null !== $part && \is_string($part['data'] ?? null)) {
                return new ConversationAttachment($conversation, $message, $place, \is_string($part['name'] ?? null) ? $part['name'] : '', \is_string($part['format'] ?? null) ? $part['format'] : '', (string) base64_decode($part['data'], true));
            }
        }

        return null;
    }

    public function replaceFrom(string $conversation, int $position, array $messages): void
    {
        $before = $this->messages[$conversation] ?? [];
        $kept = array_filter($before, static fn (ConversationMessage $message): bool => $message->position < $position);

        foreach ($messages as $message) {
            $kept[$message->position] = self::refilled($message, $before);
        }

        $this->messages[$conversation] = $kept;
    }

    /**
     * Le message, avec le contenu des pièces jointes qu'il ne porte plus repris de sa version gardée.
     *
     * @param array<int, ConversationMessage> $before
     */
    private static function refilled(ConversationMessage $message, array $before): ConversationMessage
    {
        $known = array_values(array_filter($before, static fn (ConversationMessage $old): bool => $old->id === $message->id))[0] ?? null;

        if (null === $known) {
            return $message;
        }

        $voice = $message->voice();

        if (null !== $voice && !isset($voice['data']) && isset($known->voice()['data'])) {
            $message = $message->withContent(['voice' => ['data' => $known->voice()['data']] + $voice] + $message->content);
        }

        if ([] === $message->files()) {
            return $message;
        }

        $old = $known->files();
        $parts = $message->parts();

        foreach ($message->files() as $place => $part) {
            if (!isset($part['data']) && isset($old[$place]['data'])) {
                $parts[$place]['data'] = $old[$place]['data'];
            }
        }

        return $message->withParts($parts);
    }

    private static function withoutFiles(ConversationMessage $message): ConversationMessage
    {
        $voice = $message->voice();

        if (null !== $voice && isset($voice['data'])) {
            unset($voice['data']);
            $message = $message->withContent(['voice' => $voice] + $message->content);
        }

        if ([] === $message->files()) {
            return $message;
        }

        $parts = $message->parts();

        foreach (array_keys($message->files()) as $place) {
            unset($parts[$place]['data']);
        }

        return $message->withParts($parts);
    }

    public function remove(string $conversation): void
    {
        unset($this->conversations[$conversation], $this->messages[$conversation]);
    }
}
