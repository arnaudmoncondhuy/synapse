<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\MessageRole;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Les conversations dans la base de l'application.
 */
final readonly class DoctrineConversations implements Conversations
{
    public const string TABLE = 'synapse_conversation';

    public const string MESSAGES = 'synapse_conversation_message';

    private const array TYPES = [
        'created_at' => Types::DATETIME_IMMUTABLE,
        'last_active_at' => Types::DATETIME_IMMUTABLE,
        'trashed_at' => Types::DATETIME_IMMUTABLE,
        'doing_since' => Types::DATETIME_IMMUTABLE,
        'summary_through' => Types::INTEGER,
        'paused' => Types::JSON,
    ];

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function add(Conversation $conversation): void
    {
        $this->connection->insert(self::TABLE, ['id' => $conversation->id, 'account' => $conversation->account, 'subject' => $conversation->subject, 'purpose' => $conversation->purpose, 'created_at' => $conversation->createdAt] + self::changing($conversation), self::TYPES);
    }

    public function update(Conversation $conversation): void
    {
        $this->connection->update(self::TABLE, self::changing($conversation), ['id' => $conversation->id], self::TYPES);
    }

    public function find(string $id): ?Conversation
    {
        $row = $this->select()->where('id = :id')->setParameter('id', $id)->fetchAssociative();

        return false === $row ? null : $this->conversation($row);
    }

    public function latest(?string $account, ?string $subject = null, int $limit = 50): array
    {
        $query = $this->select()->where('trashed_at IS NULL')->orderBy('last_active_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults($limit);

        if (null === $account) {
            $query->andWhere('account IS NULL');
        } else {
            $query->andWhere('account = :account')->setParameter('account', $account);
        }

        if (null !== $subject) {
            $query->andWhere('subject = :subject')->setParameter('subject', $subject);
        }

        return array_values(array_map($this->conversation(...), $query->fetchAllAssociative()));
    }

    public function messages(string $conversation, int $from = 0): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'conversation', 'position', 'role', 'content', 'created_at')
            ->from(self::MESSAGES)
            ->where('conversation = :conversation')
            ->andWhere('position >= :from')
            ->setParameter('conversation', $conversation)
            ->setParameter('from', $from)
            ->orderBy('position', 'ASC')
            ->fetchAllAssociative();

        return array_values(array_map(function (array $row): ConversationMessage {
            $content = $this->connection->convertToPHPValue($row['content'], Types::JSON);
            $createdAt = $this->connection->convertToPHPValue($row['created_at'], Types::DATETIME_IMMUTABLE);
            \assert($createdAt instanceof \DateTimeImmutable);

            return new ConversationMessage((string) $row['id'], (string) $row['conversation'], (int) $row['position'], MessageRole::from((string) $row['role']), self::map($content), $createdAt);
        }, $rows));
    }

    public function replaceFrom(string $conversation, int $position, array $messages): void
    {
        $this->connection->transactional(function () use ($conversation, $position, $messages): void {
            $this->connection->executeStatement('DELETE FROM '.self::MESSAGES.' WHERE conversation = ? AND position >= ?', [$conversation, $position]);

            foreach ($messages as $message) {
                $this->connection->insert(self::MESSAGES, [
                    'id' => $message->id,
                    'conversation' => $conversation,
                    'position' => $message->position,
                    'role' => $message->role->value,
                    'content' => $message->content,
                    'created_at' => $message->createdAt,
                ], ['position' => Types::INTEGER, 'content' => Types::JSON, 'created_at' => Types::DATETIME_IMMUTABLE]);
            }
        });
    }

    public function remove(string $conversation): void
    {
        $this->connection->transactional(function () use ($conversation): void {
            $this->connection->delete(self::MESSAGES, ['conversation' => $conversation]);
            $this->connection->delete(self::TABLE, ['id' => $conversation]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function changing(Conversation $conversation): array
    {
        return [
            'title' => $conversation->title,
            'last_active_at' => $conversation->lastActiveAt,
            'trashed_at' => $conversation->trashedAt,
            'summary' => $conversation->summary,
            'summary_through' => $conversation->summaryThrough,
            'doing' => $conversation->doing,
            'doing_since' => $conversation->doingSince,
            'paused' => $conversation->paused,
        ];
    }

    private function select(): \Doctrine\DBAL\Query\QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('id', 'account', 'subject', 'purpose', 'title', 'created_at', 'last_active_at', 'trashed_at', 'summary', 'summary_through', 'doing', 'doing_since', 'paused')
            ->from(self::TABLE);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function conversation(array $row): Conversation
    {
        $date = fn (mixed $value): ?\DateTimeImmutable => null === $value ? null : self::date($this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE));
        $paused = null === $row['paused'] ? null : self::map($this->connection->convertToPHPValue($row['paused'], Types::JSON));
        $createdAt = $date($row['created_at']);
        $lastActiveAt = $date($row['last_active_at']);
        \assert(null !== $createdAt && null !== $lastActiveAt);

        return new Conversation(
            (string) $row['id'],
            null === $row['account'] ? null : (string) $row['account'],
            null === $row['subject'] ? null : (string) $row['subject'],
            (string) $row['purpose'],
            (string) $row['title'],
            $createdAt,
            $lastActiveAt,
            $date($row['trashed_at']),
            null === $row['summary'] ? null : (string) $row['summary'],
            null === $row['summary_through'] ? null : (int) $row['summary_through'],
            null === $row['doing'] ? null : (string) $row['doing'],
            $date($row['doing_since']),
            $paused,
        );
    }

    private static function date(mixed $value): \DateTimeImmutable
    {
        \assert($value instanceof \DateTimeImmutable);

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        $map = [];

        foreach (\is_array($value) ? $value : [] as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
