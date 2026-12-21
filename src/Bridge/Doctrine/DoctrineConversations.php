<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\MessageRole;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Types\Types;

/**
 * Les conversations dans la base de l'application.
 *
 * Le contenu des pièces jointes se range dans sa propre table : le message n'en garde que le nom
 * et le type, et le fil se dessine sans lire un seul fichier.
 */
final readonly class DoctrineConversations implements Conversations
{
    public const string TABLE = 'synapse_conversation';

    public const string MESSAGES = 'synapse_conversation_message';

    public const string ATTACHMENTS = 'synapse_conversation_attachment';

    private const array TYPES = [
        'created_at' => Types::DATETIME_IMMUTABLE,
        'last_active_at' => Types::DATETIME_IMMUTABLE,
        'trashed_at' => Types::DATETIME_IMMUTABLE,
        'doing_since' => Types::DATETIME_IMMUTABLE,
        'unread_since' => Types::DATETIME_IMMUTABLE,
        'summary_through' => Types::INTEGER,
        'paused' => Types::JSON,
        'main' => Types::BOOLEAN,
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

    public function main(?string $account): ?Conversation
    {
        $query = $this->select()->where('main = :main')->andWhere('trashed_at IS NULL')->setParameter('main', true, Types::BOOLEAN)->setMaxResults(1);

        if (null === $account) {
            $query->andWhere('account IS NULL');
        } else {
            $query->andWhere('account = :account')->setParameter('account', $account);
        }

        $row = $query->fetchAssociative();

        return false === $row ? null : $this->conversation($row);
    }

    public function message(string $id): ?ConversationMessage
    {
        $row = $this->connection->createQueryBuilder()
            ->select('id', 'conversation', 'position', 'role', 'content', 'created_at')
            ->from(self::MESSAGES)
            ->where('id = :id')
            ->setParameter('id', $id)
            ->fetchAssociative();

        return false === $row ? null : $this->row($row);
    }

    public function latest(?string $account, ?string $subject = null, int $limit = 50): array
    {
        $query = $this->select()->where('trashed_at IS NULL')->orderBy('last_active_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults($limit);

        if (null === $account) {
            $query->andWhere('account IS NULL');
        } else {
            $query->andWhere('account = :account')->setParameter('account', $account);
        }

        if (null === $subject) {
            $query->andWhere('subject IS NULL');
        } else {
            $query->andWhere('subject = :subject')->setParameter('subject', $subject);
        }

        return array_values(array_map($this->conversation(...), $query->fetchAllAssociative()));
    }

    public function search(?string $account, ?string $subject, string $words, int $limit = 50, int $offset = 0, bool $trashed = false): array
    {
        $query = $this->select()->where($trashed ? 'trashed_at IS NOT NULL' : 'trashed_at IS NULL')->orderBy('last_active_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults($limit)->setFirstResult($offset);

        if (null === $account) {
            $query->andWhere('account IS NULL');
        } else {
            $query->andWhere('account = :account')->setParameter('account', $account);
        }

        if (null === $subject) {
            $query->andWhere('subject IS NULL');
        } else {
            $query->andWhere('subject = :subject')->setParameter('subject', $subject);
        }

        $words = mb_strtolower(trim($words));

        if ('' !== $words) {
            // Le contenu se range en JSON, où une lettre accentuée s'écrit « \u00e9 » : les mots
            // se cherchent sous les deux écritures.
            $escaped = substr((string) json_encode($words, \JSON_PRESERVE_ZERO_FRACTION), 1, -1);
            $content = \sprintf('LOWER(CAST(m.content AS %s))', $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? 'CHAR' : 'TEXT');
            $inMessages = $this->connection->createQueryBuilder()
                ->select('1')
                ->from(self::MESSAGES, 'm')
                ->where('m.conversation = '.self::TABLE.'.id')
                ->andWhere(\sprintf("(%1\$s LIKE :plain ESCAPE '!' OR %1\$s LIKE :escaped ESCAPE '!')", $content));
            $query->andWhere(\sprintf("(LOWER(title) LIKE :plain ESCAPE '!' OR EXISTS (%s))", $inMessages->getSQL()))
                ->setParameter('plain', '%'.self::likeless($words).'%')
                ->setParameter('escaped', '%'.self::likeless($escaped).'%');
        }

        return array_values(array_map($this->conversation(...), $query->fetchAllAssociative()));
    }

    public function messages(string $conversation, int $from = 0, bool $files = true): array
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

        $messages = array_values(array_map($this->row(...), $rows));

        return $files ? $this->withFiles($conversation, $messages) : $messages;
    }

    public function attachment(string $conversation, string $message, int $place): ?ConversationAttachment
    {
        $row = $this->connection->createQueryBuilder()
            ->select('conversation', 'message', 'place', 'name', 'format', 'data')
            ->from(self::ATTACHMENTS)
            ->where('conversation = :conversation')
            ->andWhere('message = :message')
            ->andWhere('place = :place')
            ->setParameter('conversation', $conversation)
            ->setParameter('message', $message)
            ->setParameter('place', $place, Types::INTEGER)
            ->fetchAssociative();

        return false === $row ? null : new ConversationAttachment((string) $row['conversation'], (string) $row['message'], (int) $row['place'], (string) $row['name'], (string) $row['format'], $this->bytes($row['data']));
    }

    public function replaceFrom(string $conversation, int $position, array $messages): void
    {
        $this->connection->transactional(function () use ($conversation, $position, $messages): void {
            $replaced = array_map(strval(...), $this->connection->fetchFirstColumn('SELECT id FROM '.self::MESSAGES.' WHERE conversation = ? AND position >= ?', [$conversation, $position]));
            $messages = $this->withFiles($conversation, $messages);
            $gone = array_values(array_unique([...$replaced, ...array_map(static fn (ConversationMessage $message): string => $message->id, $messages)]));

            $this->connection->executeStatement('DELETE FROM '.self::ATTACHMENTS.' WHERE conversation = ? AND message IN (?)', [$conversation, $gone], [1 => ArrayParameterType::STRING]);
            $this->connection->executeStatement('DELETE FROM '.self::MESSAGES.' WHERE conversation = ? AND position >= ?', [$conversation, $position]);

            foreach ($messages as $message) {
                $content = $message->content;

                if ([] !== $message->files()) {
                    $parts = $message->parts();

                    foreach ($message->files() as $place => $part) {
                        if (!\is_string($part['data'] ?? null)) {
                            continue;
                        }

                        $this->connection->insert(self::ATTACHMENTS, [
                            'conversation' => $conversation,
                            'message' => $message->id,
                            'place' => $place,
                            'name' => mb_substr(\is_string($part['name'] ?? null) ? $part['name'] : '', 0, 255),
                            'format' => mb_substr(\is_string($part['format'] ?? null) ? $part['format'] : '', 0, 100),
                            'data' => (string) base64_decode($part['data'], true),
                        ], ['place' => Types::INTEGER, 'data' => Types::BLOB]);
                        unset($parts[$place]['data']);
                    }

                    $content['parts'] = $parts;
                }

                $voice = $message->voice();

                if (null !== $voice && \is_string($voice['data'] ?? null)) {
                    $this->connection->insert(self::ATTACHMENTS, [
                        'conversation' => $conversation,
                        'message' => $message->id,
                        'place' => ConversationMessage::VOICE,
                        'name' => mb_substr(\is_string($voice['name'] ?? null) ? $voice['name'] : '', 0, 255),
                        'format' => mb_substr(\is_string($voice['format'] ?? null) ? $voice['format'] : '', 0, 100),
                        'data' => (string) base64_decode($voice['data'], true),
                    ], ['place' => Types::INTEGER, 'data' => Types::BLOB]);
                    unset($voice['data']);
                    $content['voice'] = $voice;
                }

                $this->connection->insert(self::MESSAGES, [
                    'id' => $message->id,
                    'conversation' => $conversation,
                    'position' => $message->position,
                    'role' => $message->role->value,
                    'content' => $content,
                    'created_at' => $message->createdAt,
                ], ['position' => Types::INTEGER, 'content' => Types::JSON, 'created_at' => Types::DATETIME_IMMUTABLE]);
            }
        });
    }

    public function remove(string $conversation): void
    {
        $this->connection->transactional(function () use ($conversation): void {
            $this->connection->delete(self::ATTACHMENTS, ['conversation' => $conversation]);
            $this->connection->delete(self::MESSAGES, ['conversation' => $conversation]);
            $this->connection->delete(self::TABLE, ['id' => $conversation]);
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    private function row(array $row): ConversationMessage
    {
        $content = $this->connection->convertToPHPValue($row['content'], Types::JSON);
        $createdAt = $this->connection->convertToPHPValue($row['created_at'], Types::DATETIME_IMMUTABLE);
        \assert($createdAt instanceof \DateTimeImmutable);

        return new ConversationMessage((string) $row['id'], (string) $row['conversation'], (int) $row['position'], MessageRole::from((string) $row['role']), self::map($content), $createdAt);
    }

    /**
     * Redonne aux pièces jointes qui ne le portent pas le contenu rangé dans leur table.
     *
     * @param list<ConversationMessage> $messages
     *
     * @return list<ConversationMessage>
     */
    private function withFiles(string $conversation, array $messages): array
    {
        $ids = array_map(static fn (ConversationMessage $message): string => $message->id, array_filter($messages, static fn (ConversationMessage $message): bool => [] !== $message->files() || null !== $message->voice()));

        if ([] === $ids) {
            return $messages;
        }

        $stored = [];

        foreach ($this->connection->fetchAllAssociative('SELECT message, place, data FROM '.self::ATTACHMENTS.' WHERE conversation = ? AND message IN (?)', [$conversation, array_values($ids)], [1 => ArrayParameterType::STRING]) as $row) {
            $stored[(string) $row['message']][(int) $row['place']] = $this->bytes($row['data']);
        }

        return array_map(static function (ConversationMessage $message) use ($stored): ConversationMessage {
            if (!isset($stored[$message->id])) {
                return $message;
            }

            $parts = $message->parts();

            foreach ($message->files() as $place => $part) {
                if (isset($stored[$message->id][$place]) && !isset($part['data'])) {
                    $parts[$place]['data'] = base64_encode($stored[$message->id][$place]);
                }
            }

            $voice = $message->voice();
            $filled = [] === $message->files() ? $message : $message->withParts($parts);

            if (null !== $voice && !isset($voice['data']) && isset($stored[$message->id][ConversationMessage::VOICE])) {
                $filled = $filled->withContent(['voice' => ['data' => base64_encode($stored[$message->id][ConversationMessage::VOICE])] + $voice] + $filled->content);
            }

            return $filled;
        }, $messages);
    }

    private function bytes(mixed $value): string
    {
        $value = $this->connection->convertToPHPValue($value, Types::BLOB);

        return \is_resource($value) ? (string) stream_get_contents($value) : (string) $value;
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
            'pace' => $conversation->pace,
            'unread_since' => $conversation->unreadSince,
            'failure' => $conversation->failure,
            'main' => $conversation->main ? true : null,
        ];
    }

    /**
     * Les mots tels quels dans un motif LIKE : ses jokers et son échappement ne jouent plus.
     */
    private static function likeless(string $words): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $words);
    }

    private function select(): \Doctrine\DBAL\Query\QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('id', 'account', 'subject', 'purpose', 'title', 'created_at', 'last_active_at', 'trashed_at', 'summary', 'summary_through', 'doing', 'doing_since', 'paused', 'pace', 'unread_since', 'failure', 'main')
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
            null === $row['pace'] ? null : (string) $row['pace'],
            $date($row['unread_since']),
            null === $row['failure'] ? null : (string) $row['failure'],
            null !== $row['main'] && (bool) $row['main'],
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
