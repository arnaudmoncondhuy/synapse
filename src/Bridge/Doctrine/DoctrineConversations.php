<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\MessageQuery;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\RecentMessages;
use ArnaudMoncondhuy\Synapse\ThreadState;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/**
 * Les conversations dans la base de l'application.
 *
 * Le contenu des pièces jointes se range dans sa propre table : le message n'en garde que le nom
 * et le type, et le fil se dessine sans lire un seul fichier.
 *
 * Chaque message garde à côté de son contenu son texte à plat (colonne `text`), les données que
 * l'application y joint (`data`, hors du contenu) et le nom de leurs clés (`data_keys`) : un
 * morceau de texte se cherche par LIKE — le contenu, en JSON, écrit une lettre accentuée
 * « \u00e9 » —, et les données changent sans que le contenu se réécrive. Un message gardé avant
 * ces colonnes a un texte nul et ses données dans son contenu, jusqu'à ce que {@see reindex()} le
 * reprenne.
 */
final readonly class DoctrineConversations implements Conversations, RecentMessages
{
    public const string TABLE = 'synapse_conversation';

    public const string MESSAGES = 'synapse_conversation_message';

    public const string ATTACHMENTS = 'synapse_conversation_attachment';

    /** Les colonnes d'un message qui le redonnent, pièces jointes exceptées. */
    private const array MESSAGE_COLUMNS = ['id', 'conversation', 'position', 'role', 'content', 'created_at', 'text', 'data'];

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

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

    public function locked(string $conversation, \Closure $change): mixed
    {
        return $this->connection->transactional(function () use ($conversation, $change): mixed {
            $this->lock($conversation);

            return $change();
        });
    }

    /**
     * Retient la ligne du fil jusqu'à la fin de la transaction : écrire la même valeur suffit, dans
     * toute base, et passe avant toute lecture.
     */
    private function lock(string $conversation): void
    {
        $this->connection->executeStatement('UPDATE '.self::TABLE.' SET id = id WHERE id = ?', [$conversation]);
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
            ->select(...self::MESSAGE_COLUMNS)
            ->from(self::MESSAGES)
            ->where('id = :id')
            ->setParameter('id', $id)
            ->fetchAssociative();

        return false === $row ? null : $this->row($row);
    }

    public function findMessages(?string $account, MessageQuery $query): array
    {
        $ids = null === $query->ids ? null : array_values(array_map(strtolower(...), array_filter($query->ids, static fn (string $id): bool => 1 === preg_match(self::UUID, $id))));

        // Un identifiant qui n'est pas un UUID ne désigne aucun message : PostgreSQL le refuserait.
        if ([] === $ids || (null !== $query->conversation && 1 !== preg_match(self::UUID, $query->conversation))) {
            return [];
        }

        $select = $this->connection->createQueryBuilder()
            ->select(...array_map(static fn (string $column): string => 'm.'.$column, self::MESSAGE_COLUMNS))
            ->from(self::MESSAGES, 'm')
            ->innerJoin('m', self::TABLE, 'c', 'c.id = m.conversation');

        if (null === $account) {
            $select->where('c.account IS NULL');
        } else {
            $select->where('c.account = :account')->setParameter('account', $account);
        }

        if (ThreadState::Kept === $query->threads) {
            $select->andWhere('c.trashed_at IS NULL');
        } elseif (ThreadState::Trashed === $query->threads) {
            $select->andWhere('c.trashed_at IS NOT NULL');
        }

        if ([] !== $query->excludedSubjects) {
            $select->andWhere('(c.subject IS NULL OR c.subject NOT IN (:excluded))')->setParameter('excluded', $query->excludedSubjects, ArrayParameterType::STRING);
        }

        if (null !== $query->role) {
            $select->andWhere('m.role = :role')->setParameter('role', $query->role->value);
        }

        if (null !== $query->containing) {
            $select->andWhere("m.text LIKE :containing ESCAPE '!'")->setParameter('containing', '%'.self::likeless($query->containing).'%');
        }

        if (null !== $query->startingWith) {
            $select->andWhere("m.text LIKE :starting ESCAPE '!'")->setParameter('starting', self::likeless($query->startingWith).'%');
        }

        if (null !== $query->withData) {
            // Les clés se gardent en liste JSON : une clé se cherche avec ses guillemets.
            $select->andWhere("m.data_keys LIKE :key ESCAPE '!'")->setParameter('key', '%'.self::likeless((string) json_encode($query->withData, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)).'%');
        }

        if (null !== $query->since) {
            $select->andWhere('m.created_at >= :since')->setParameter('since', $query->since, Types::DATETIME_IMMUTABLE);
        }

        if (null !== $query->before) {
            $select->andWhere('m.created_at < :before')->setParameter('before', $query->before, Types::DATETIME_IMMUTABLE);
        }

        if (null !== $ids) {
            $select->andWhere('m.id IN (:ids)')->setParameter('ids', $ids, ArrayParameterType::STRING);
        }

        if (null !== $query->conversation) {
            $select->andWhere('m.conversation = :conversation')->setParameter('conversation', strtolower($query->conversation));
        }

        $order = $query->newestFirst ? 'DESC' : 'ASC';
        $select->orderBy('m.created_at', $order)->addOrderBy('m.conversation', $order)->addOrderBy('m.position', $order);

        if (null !== $query->limit) {
            $select->setMaxResults($query->limit);
        }

        return array_values(array_map($this->row(...), $select->fetchAllAssociative()));
    }

    public function findConversations(?string $account, ConversationQuery $query): array
    {
        $select = $this->select();

        if (null === $account) {
            $select->where('account IS NULL');
        } else {
            $select->where('account = :account')->setParameter('account', $account);
        }

        if (ThreadState::Kept === $query->threads) {
            $select->andWhere('trashed_at IS NULL');
        } elseif (ThreadState::Trashed === $query->threads) {
            $select->andWhere('trashed_at IS NOT NULL');
        }

        if (null !== $query->subject) {
            $select->andWhere('subject = :subject')->setParameter('subject', $query->subject);
        }

        if ($query->withoutSubject) {
            $select->andWhere('subject IS NULL');
        }

        if (null !== $query->trashedBefore) {
            $select->andWhere('trashed_at IS NOT NULL')->andWhere('trashed_at < :trashed_before')->setParameter('trashed_before', $query->trashedBefore, Types::DATETIME_IMMUTABLE);
        }

        if (null !== $query->purpose) {
            $select->andWhere('purpose = :purpose')->setParameter('purpose', $query->purpose);
        }

        $this->saying($select, $query->words);

        if ($query->mainFirst) {
            // `main` est nul pour les autres fils, et chaque base range les valeurs nulles à sa façon.
            $select->addOrderBy('CASE WHEN main = :main THEN 0 ELSE 1 END', 'ASC')->setParameter('main', true, Types::BOOLEAN);
        }

        $select->addOrderBy(ThreadState::Trashed === $query->threads ? 'trashed_at' : 'last_active_at', 'DESC')->addOrderBy('id', 'DESC');

        if (null !== $query->limit) {
            $select->setMaxResults($query->limit);
        }

        $select->setFirstResult($query->offset);

        return array_values(array_map($this->conversation(...), $select->fetchAllAssociative()));
    }

    public function replaceData(string $message, array $data): bool
    {
        if (1 !== preg_match(self::UUID, $message)) {
            return false;
        }

        $row = $this->connection->createQueryBuilder()
            ->select(...self::MESSAGE_COLUMNS)
            ->from(self::MESSAGES)
            ->where('id = :id')
            ->setParameter('id', $message)
            ->fetchAssociative();

        if (false === $row) {
            return false;
        }

        $changed = $this->row($row)->withData($data);

        // Gardé avant que ses données vivent à part, le message est repris d'abord : texte à plat,
        // contenu sans ses données. Une reprise faite ailleurs entre-temps laisse la suite écrire.
        if (null === $row['text'] && 1 === $this->upgrade($changed)) {
            return true;
        }

        $this->connection->executeStatement(
            'UPDATE '.self::MESSAGES.' SET data = ?, data_keys = ? WHERE id = ?',
            [[] === $changed->data() ? null : $changed->data(), $changed->dataKeys, $changed->id],
            [Types::JSON, Types::TEXT, Types::GUID],
        );

        return true;
    }

    public function annotate(string $message, array $marks): bool
    {
        if (1 !== preg_match(self::UUID, $message)) {
            return false;
        }

        $content = $this->connection->fetchOne('SELECT content FROM '.self::MESSAGES.' WHERE id = ?', [$message]);

        if (false === $content) {
            return false;
        }

        $content = array_filter($marks, static fn (mixed $mark): bool => null !== $mark) + array_diff_key(self::map($this->connection->convertToPHPValue($content, Types::JSON)), $marks);
        $this->connection->update(self::MESSAGES, ['content' => $content], ['id' => $message], ['content' => Types::JSON]);

        return true;
    }

    /**
     * Range à plat le texte et les données jointes des messages gardés avant que la table les garde
     * à part, pour qu'on y cherche. Sans danger quand rien ne reste à reprendre, ou qu'une réponse
     * s'écrit au même moment.
     *
     * @param int $batch le nombre de messages repris à chaque passage
     *
     * @return int le nombre de messages repris
     */
    public function reindex(int $batch = 500): int
    {
        $done = 0;

        do {
            $rows = $this->connection->createQueryBuilder()
                ->select(...self::MESSAGE_COLUMNS)
                ->from(self::MESSAGES)
                ->where('text IS NULL')
                ->orderBy('id', 'ASC')
                ->setMaxResults(max(1, $batch))
                ->fetchAllAssociative();

            foreach ($rows as $row) {
                $done += $this->upgrade($this->row($row));
            }
        } while (\count($rows) >= max(1, $batch));

        return $done;
    }

    /**
     * Écrit le texte à plat d'un message gardé avant lui, ses données à part de son contenu.
     *
     * @return int 1 quand il a été repris ici, 0 quand une autre reprise l'a fait avant
     */
    private function upgrade(ConversationMessage $message): int
    {
        $content = $message->content;
        unset($content['data']);

        return (int) $this->connection->executeStatement(
            'UPDATE '.self::MESSAGES.' SET content = ?, text = ?, data = ?, data_keys = ? WHERE id = ? AND text IS NULL',
            [$content, $message->text, [] === $message->data() ? null : $message->data(), $message->dataKeys, $message->id],
            [Types::JSON, Types::TEXT, Types::JSON, Types::TEXT, Types::GUID],
        );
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

        $this->saying($query, $words);

        return array_values(array_map($this->conversation(...), $query->fetchAllAssociative()));
    }

    /**
     * Ne garde que les fils dont le titre ou un message contient ces mots ; sans mots, tous.
     */
    private function saying(QueryBuilder $query, string $words): void
    {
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
    }

    public function messages(string $conversation, int $from = 0, bool $files = true): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select(...self::MESSAGE_COLUMNS)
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

    public function lastMessages(string $conversation, int $limit): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select(...self::MESSAGE_COLUMNS)
            ->from(self::MESSAGES)
            ->where('conversation = :conversation')
            ->setParameter('conversation', $conversation)
            ->orderBy('position', 'DESC')
            ->setMaxResults($limit)
            ->fetchAllAssociative();

        return array_values(array_map($this->row(...), array_reverse($rows)));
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
                unset($content['data']);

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
                    'text' => $message->text,
                    'data' => [] === $message->data() ? null : $message->data(),
                    'data_keys' => $message->dataKeys,
                ], ['position' => Types::INTEGER, 'content' => Types::JSON, 'created_at' => Types::DATETIME_IMMUTABLE, 'text' => Types::TEXT, 'data' => Types::JSON, 'data_keys' => Types::TEXT]);
            }
        });
    }

    public function remove(string $conversation): void
    {
        $this->connection->transactional(function () use ($conversation): void {
            $this->lock($conversation);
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
        $content = self::map($this->connection->convertToPHPValue($row['content'], Types::JSON));
        $createdAt = $this->connection->convertToPHPValue($row['created_at'], Types::DATETIME_IMMUTABLE);
        \assert($createdAt instanceof \DateTimeImmutable);

        // Un message au texte à plat garde ses données à part ; un message plus ancien, dans son
        // contenu.
        if (null !== $row['text']) {
            unset($content['data']);
            $data = null === $row['data'] ? null : $this->connection->convertToPHPValue($row['data'], Types::JSON);

            if (\is_array($data) && [] !== $data) {
                $content['data'] = $data;
            }
        }

        return new ConversationMessage((string) $row['id'], (string) $row['conversation'], (int) $row['position'], MessageRole::from((string) $row['role']), $content, $createdAt);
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

    private function select(): QueryBuilder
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
