<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\EncryptsText;
use ArnaudMoncondhuy\Synapse\MessageQuery;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\RecentMessages;
use ArnaudMoncondhuy\Synapse\SearchClosed;
use ArnaudMoncondhuy\Synapse\ThreadState;
use ArnaudMoncondhuy\Synapse\TitleSource;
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
 *
 * Avec le chiffreur de l'application, tout ce qui porte du texte se range fermé, dans les mêmes
 * colonnes. D'un fil, la colonne `paused` tient alors le nom, le résumé, l'étape, l'échec et la
 * réponse arrêtée, chacun chiffré, et les colonnes de ceux-ci restent vides. D'un message, le contenu
 * et les données sont chiffrés, et le texte à plat reste vide. D'une pièce jointe, le contenu chiffré
 * porte aussi le nom et le type, et sa place se compte en dessous de {@see ConversationMessage::VOICE}.
 * Une ligne écrite en clair se relit comme elle est.
 */
final readonly class DoctrineConversations implements Conversations, RecentMessages, EncryptsText
{
    public const string TABLE = 'synapse_conversation';

    public const string MESSAGES = 'synapse_conversation_message';

    public const string ATTACHMENTS = 'synapse_conversation_attachment';

    /** Les colonnes d'un message qui le redonnent, pièces jointes exceptées. */
    private const array MESSAGE_COLUMNS = ['id', 'conversation', 'position', 'role', 'content', 'created_at', 'text', 'data'];

    /** Les colonnes d'un message qui portent ce qu'il dit. */
    private const array SAID = ['content' => Types::JSON, 'text' => Types::TEXT, 'data' => Types::JSON, 'data_keys' => Types::TEXT];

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
        private ConversationVault $vault = new ConversationVault(),
    ) {
    }

    public function encryptsText(): bool
    {
        return $this->vault->closes();
    }

    public function add(Conversation $conversation): void
    {
        $this->connection->insert(self::TABLE, ['id' => $conversation->id, 'account' => $conversation->account, 'subject' => $conversation->subject, 'purpose' => $conversation->purpose, 'created_at' => $conversation->createdAt] + $this->changing($conversation), self::TYPES);
    }

    public function update(Conversation $conversation): void
    {
        $this->connection->update(self::TABLE, $this->changing($conversation, $this->unopened($conversation)), ['id' => $conversation->id], self::TYPES);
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

        return false === $row ? null : $this->row($row, $this->owner((string) $row['conversation']));
    }

    public function findMessages(?string $account, MessageQuery $query): array
    {
        if ($this->vault->closes() && (null !== $query->containing || null !== $query->startingWith)) {
            throw new SearchClosed();
        }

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

        return $this->rows($select->fetchAllAssociative(), static fn (): ?string => $account);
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

        $owner = $this->owner((string) $row['conversation']);
        $closed = $this->sealed($row);

        if ($closed && !$this->vault->closes()) {
            throw new \LogicException('Les données d\'un message chiffré ne se changent pas sans le chiffreur de synapse.conversation_cipher.');
        }

        $changed = $this->row($row, $owner)->withData($data);

        if ($closed || $this->vault->closes()) {
            $said = $this->said($changed, $owner);
            $this->connection->update(self::MESSAGES, $closed ? ['data' => $said['data'], 'data_keys' => $said['data_keys']] : $said, ['id' => $message], self::SAID);

            return true;
        }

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

        $row = $this->connection->fetchAssociative('SELECT '.implode(', ', self::MESSAGE_COLUMNS).' FROM '.self::MESSAGES.' WHERE id = ?', [$message]);

        if (false === $row) {
            return false;
        }

        $kept = array_filter($marks, static fn (mixed $mark): bool => null !== $mark);
        $closed = $this->sealed($row);

        if ($closed || $this->vault->closes()) {
            $owner = $this->owner((string) $row['conversation']);
            $read = $this->row($row, $owner);

            // Un message qui ne s'ouvre pas reste tel quel : l'écrire perdrait ce qu'il garde.
            if (!$read->unreadable()) {
                $said = $this->said($read->withContent($kept + array_diff_key($read->content, $marks)), $owner);
                $this->connection->update(self::MESSAGES, $closed ? ['content' => $said['content']] : $said, ['id' => $message], self::SAID);
            }

            return true;
        }

        $content = $kept + array_diff_key(self::map($this->connection->convertToPHPValue($row['content'], Types::JSON)), $marks);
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
                $done += $this->upgrade($this->row($row, $this->owner((string) $row['conversation'])));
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
        return (int) $this->connection->executeStatement(
            'UPDATE '.self::MESSAGES.' SET content = ?, text = ?, data = ?, data_keys = ? WHERE id = ? AND text IS NULL',
            [...array_values($this->said($message, $this->owner($message->conversation))), $message->id],
            [...array_values(self::SAID), Types::GUID],
        );
    }

    /**
     * Chiffre ce que les fils ont gardé en clair, un fil à la fois, pièces jointes comprises. Sans
     * danger quand rien ne reste à chiffrer, ou qu'une réponse s'écrit au même moment.
     *
     * @return int le nombre de fils chiffrés
     *
     * @throws \LogicException sans chiffreur
     */
    public function encryptKept(): int
    {
        if (!$this->vault->closes()) {
            throw new \LogicException('Aucun chiffreur n\'est nommé : réglez synapse.conversation_cipher.');
        }

        $done = 0;

        foreach ($this->connection->fetchFirstColumn('SELECT id FROM '.self::TABLE.' ORDER BY id') as $id) {
            $id = (string) $id;
            $done += $this->locked($id, function () use ($id): int {
                $conversation = $this->find($id);

                if (null === $conversation || !$this->keepsClear($id)) {
                    return 0;
                }

                $this->update($conversation);
                $this->replaceFrom($id, 0, $this->messages($id));

                return 1;
            });
        }

        return $done;
    }

    /**
     * Si le chiffreur rouvre ce qu'il chiffre pour le compte du fil le plus récent ; nul sans chiffreur
     * ou sans fil, faute de compte à essayer.
     */
    public function cipherWorks(): ?bool
    {
        $latest = $this->vault->closes() ? $this->connection->createQueryBuilder()->select('account')->from(self::TABLE)->orderBy('last_active_at', 'DESC')->setMaxResults(1)->fetchAssociative() : false;

        if (false === $latest) {
            return null;
        }

        $account = null === $latest['account'] ? null : (string) $latest['account'];
        $text = 'Un essai du chiffreur, avec un accent : é.';

        try {
            $sealed = $this->vault->seal($text, $account);
        } catch (\RuntimeException) {
            return false;
        }

        return !str_contains($sealed, $text) && $text === $this->vault->open($sealed, $account);
    }

    /**
     * Si quelque chose de ce fil est encore rangé en clair.
     */
    private function keepsClear(string $conversation): bool
    {
        $row = $this->connection->fetchAssociative('SELECT title, summary, doing, failure, paused FROM '.self::TABLE.' WHERE id = ?', [$conversation]);

        if (false === $row) {
            return false;
        }

        $paused = null === $row['paused'] ? null : $this->connection->convertToPHPValue($row['paused'], Types::JSON);

        return !ConversationVault::isSealedThread($paused)
            || '' !== $row['title'] || null !== $row['summary'] || null !== $row['doing'] || null !== $row['failure']
            || array_any($this->connection->fetchAllAssociative('SELECT content FROM '.self::MESSAGES.' WHERE conversation = ?', [$conversation]), fn (array $row): bool => !$this->sealed($row))
            || false !== $this->connection->fetchOne('SELECT place FROM '.self::ATTACHMENTS.' WHERE conversation = ? AND place >= ?', [$conversation, ConversationMessage::VOICE]);
    }

    /**
     * Si la base garde encore du texte de conversation en clair : un nom, un résumé, une étape, un
     * échec, un accord en attente, un message ou une pièce jointe.
     */
    public function keepsClearText(): bool
    {
        $clear = fn (string $column): string => \sprintf("%s NOT LIKE '{\"%s\"%%'", $this->asText($column), ConversationVault::SEALED);

        return array_any([
            'SELECT 1 FROM '.self::TABLE." WHERE title <> '' OR summary IS NOT NULL OR doing IS NOT NULL OR failure IS NOT NULL OR (paused IS NOT NULL AND (".$clear('paused').' OR '.$this->asText('paused')." LIKE '%\"paused\":{%'))",
            'SELECT 1 FROM '.self::MESSAGES.' WHERE '.$clear('content'),
            'SELECT 1 FROM '.self::ATTACHMENTS.' WHERE place >= '.ConversationMessage::VOICE,
        ], fn (string $query): bool => false !== $this->connection->fetchOne($this->connection->getDatabasePlatform()->modifyLimitQuery($query, 1)));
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

        if ('' !== $words && $this->vault->closes()) {
            throw new SearchClosed();
        }

        if ('' !== $words) {
            // Le contenu se range en JSON, où une lettre accentuée s'écrit « \u00e9 » : les mots
            // se cherchent sous les deux écritures.
            $escaped = substr((string) json_encode($words, \JSON_PRESERVE_ZERO_FRACTION), 1, -1);
            $content = \sprintf('LOWER(%s)', $this->asText('m.content'));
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

        $messages = $this->rows($rows, $this->owner($conversation));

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

        return $this->rows(array_reverse($rows), $this->owner($conversation));
    }

    public function attachment(string $conversation, string $message, int $place): ?ConversationAttachment
    {
        $row = $this->connection->createQueryBuilder()
            ->select('conversation', 'message', 'place', 'name', 'format', 'data')
            ->from(self::ATTACHMENTS)
            ->where('conversation = :conversation')
            ->andWhere('message = :message')
            ->andWhere('place IN (:places)')
            ->setParameter('conversation', $conversation)
            ->setParameter('message', $message)
            ->setParameter('places', [$place, self::sealedPlace($place)], ArrayParameterType::INTEGER)
            ->fetchAssociative();

        if (false === $row) {
            return null;
        }

        [$kept, $bytes, $name, $format] = $this->file($row, $this->owner($conversation));

        return null === $bytes ? null : new ConversationAttachment((string) $row['conversation'], (string) $row['message'], $kept, $name ?? (string) $row['name'], $format ?? (string) $row['format'], $bytes);
    }

    public function replaceFrom(string $conversation, int $position, array $messages): void
    {
        $this->connection->transactional(function () use ($conversation, $position, $messages): void {
            $replaced = array_map(strval(...), $this->connection->fetchFirstColumn('SELECT id FROM '.self::MESSAGES.' WHERE conversation = ? AND position >= ?', [$conversation, $position]));
            $messages = $this->withFiles($conversation, $messages);
            $gone = array_values(array_unique([...$replaced, ...array_map(static fn (ConversationMessage $message): string => $message->id, $messages)]));
            $closed = $this->unopenedMessages($messages);
            $missing = self::missingFiles($messages);
            $owner = $this->owner($conversation);

            // Ce qui ne s'ouvre pas se range à nouveau tel quel : la clé peut revenir.
            $this->connection->executeStatement('DELETE FROM '.self::ATTACHMENTS.' WHERE conversation = ? AND message IN (?)', [$conversation, array_values(array_diff($gone, array_keys($closed), array_keys($missing)))], [1 => ArrayParameterType::STRING]);

            foreach ($missing as $id => $places) {
                $this->connection->executeStatement('DELETE FROM '.self::ATTACHMENTS.' WHERE conversation = ? AND message = ? AND place NOT IN (?)', [$conversation, $id, $places], [2 => ArrayParameterType::INTEGER]);
            }

            $this->connection->executeStatement('DELETE FROM '.self::MESSAGES.' WHERE conversation = ? AND position >= ?', [$conversation, $position]);

            foreach ($messages as $message) {
                $content = $message->content;

                if ([] !== $message->files()) {
                    $parts = $message->parts();

                    foreach ($message->files() as $place => $part) {
                        if (!\is_string($part['data'] ?? null)) {
                            continue;
                        }

                        $this->keepFile($conversation, $message->id, $place, $part, $owner);
                        unset($parts[$place]['data']);
                    }

                    $content['parts'] = $parts;
                }

                $voice = $message->voice();

                if (null !== $voice && \is_string($voice['data'] ?? null)) {
                    $this->keepFile($conversation, $message->id, ConversationMessage::VOICE, $voice, $owner);
                    unset($voice['data']);
                    $content['voice'] = $voice;
                }

                $this->connection->insert(self::MESSAGES, [
                    'id' => $message->id,
                    'conversation' => $conversation,
                    'position' => $message->position,
                    'role' => $message->role->value,
                    'created_at' => $message->createdAt,
                ] + ($closed[$message->id] ?? $this->said($message->withContent($content), $owner)), ['position' => Types::INTEGER, 'created_at' => Types::DATETIME_IMMUTABLE] + self::SAID);
            }
        });
    }

    /**
     * Ce que la base garde des messages qui ne s'ouvrent pas, tel quel.
     *
     * @param list<ConversationMessage> $messages
     *
     * @return array<string, array<string, mixed>>
     */
    private function unopenedMessages(array $messages): array
    {
        $ids = array_values(array_map(static fn (ConversationMessage $message): string => $message->id, array_filter($messages, static fn (ConversationMessage $message): bool => $message->unreadable())));
        $kept = [];

        foreach ([] === $ids ? [] : $this->connection->fetchAllAssociative('SELECT id, content, text, data, data_keys FROM '.self::MESSAGES.' WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]) as $row) {
            $kept[(string) $row['id']] = [
                'content' => $this->connection->convertToPHPValue($row['content'], Types::JSON),
                'text' => $row['text'],
                'data' => null === $row['data'] ? null : $this->connection->convertToPHPValue($row['data'], Types::JSON),
                'data_keys' => $row['data_keys'],
            ];
        }

        return $kept;
    }

    /**
     * Les places des pièces jointes dont le contenu manque encore une fois leur table lue, par
     * message, telles que la table les compte, en clair et fermées.
     *
     * @param list<ConversationMessage> $messages
     *
     * @return array<string, list<int>>
     */
    private static function missingFiles(array $messages): array
    {
        $missing = [];

        foreach ($messages as $message) {
            $voice = $message->voice();

            foreach ($message->files() + (null === $voice ? [] : [ConversationMessage::VOICE => $voice]) as $place => $part) {
                if (!\is_string($part['data'] ?? null)) {
                    $missing[$message->id] = [...$missing[$message->id] ?? [], $place, self::sealedPlace($place)];
                }
            }
        }

        return $missing;
    }

    /**
     * Ce que dit un message, tel que ses colonnes le gardent : fermé quand l'application a un
     * chiffreur. Le nom des clés de ses données reste lisible, pour qu'on les y cherche.
     *
     * @param \Closure(): ?string $owner
     *
     * @return array{content: array<string, mixed>, text: string, data: array<mixed>|null, data_keys: string|null}
     */
    private function said(ConversationMessage $message, \Closure $owner): array
    {
        $content = $message->content;
        unset($content['data']);
        $data = [] === $message->data() ? null : $message->data();

        if (!$this->vault->closes()) {
            return ['content' => $content, 'text' => $message->text, 'data' => $data, 'data_keys' => $message->dataKeys];
        }

        return ['content' => $this->vault->sealValue($content, $owner()), 'text' => '', 'data' => null === $data ? null : $this->vault->sealValue($data, $owner()), 'data_keys' => $message->dataKeys];
    }

    /**
     * @param array<mixed>        $part
     * @param \Closure(): ?string $owner
     */
    private function keepFile(string $conversation, string $message, int $place, array $part, \Closure $owner): void
    {
        $name = mb_substr(\is_string($part['name'] ?? null) ? $part['name'] : '', 0, 255);
        $format = mb_substr(\is_string($part['format'] ?? null) ? $part['format'] : '', 0, 100);
        $bytes = (string) base64_decode(\is_string($part['data'] ?? null) ? $part['data'] : '', true);

        if ($this->vault->closes()) {
            // Le nom et le type tiennent sur la première ligne ; le JSON n'en contient jamais d'autre.
            $bytes = $this->vault->seal(json_encode([$name, $format], \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR)."\n".$bytes, $owner());
            $place = self::sealedPlace($place);
            $name = $format = '';
        }

        $this->connection->insert(self::ATTACHMENTS, ['conversation' => $conversation, 'message' => $message, 'place' => $place, 'name' => $name, 'format' => $format, 'data' => $bytes], ['place' => Types::INTEGER, 'data' => Types::BLOB]);
    }

    /**
     * Une pièce jointe lue dans sa table : sa place, son contenu — nul quand il ne s'ouvre pas —, puis,
     * quand elle était fermée, son nom et son type.
     *
     * @param array<string, mixed> $row
     * @param \Closure(): ?string  $owner
     *
     * @return array{int, ?string, ?string, ?string}
     */
    private function file(array $row, \Closure $owner): array
    {
        $place = (int) $row['place'];
        $bytes = $this->bytes($row['data']);

        if ($place >= ConversationMessage::VOICE) {
            return [$place, $bytes, null, null];
        }

        $opened = $this->vault->open($bytes, $this->vault->closes() ? $owner() : null) ?? '';
        $end = strpos($opened, "\n");

        if (false === $end) {
            return [self::sealedPlace($place), null, null, null];
        }

        $named = json_decode(substr($opened, 0, $end), true);

        return [self::sealedPlace($place), substr($opened, $end + 1), \is_array($named) && \is_string($named[0] ?? null) ? $named[0] : '', \is_array($named) && \is_string($named[1] ?? null) ? $named[1] : ''];
    }

    /**
     * La place d'une pièce jointe fermée, sous toutes celles des pièces en clair ; et l'inverse.
     */
    private static function sealedPlace(int $place): int
    {
        return 2 * ConversationMessage::VOICE - 1 - $place;
    }

    /**
     * Le compte du fil, lu en base la première fois qu'on le demande.
     *
     * @return \Closure(): ?string
     */
    private function owner(string $conversation): \Closure
    {
        $read = null;

        return function () use ($conversation, &$read): ?string {
            $read ??= $this->connection->fetchAssociative('SELECT account FROM '.self::TABLE.' WHERE id = ?', [$conversation]) ?: throw new \LogicException(\sprintf('Le fil « %s » n\'existe plus.', $conversation));

            return null === $read['account'] ? null : (string) $read['account'];
        };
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
     * @param array<array-key, array<string, mixed>> $rows
     * @param \Closure(): ?string                    $owner
     *
     * @return list<ConversationMessage>
     */
    private function rows(array $rows, \Closure $owner): array
    {
        return array_values(array_map(fn (array $row): ConversationMessage => $this->row($row, $owner), $rows));
    }

    /**
     * Si cette ligne garde un message fermé.
     *
     * @param array<string, mixed> $row
     */
    private function sealed(array $row): bool
    {
        return ConversationVault::isSealed($this->connection->convertToPHPValue($row['content'], Types::JSON));
    }

    /**
     * @param array<string, mixed> $row
     * @param \Closure(): ?string  $owner le compte du fil, demandé seulement pour ouvrir une ligne fermée
     */
    private function row(array $row, \Closure $owner): ConversationMessage
    {
        $content = self::map($this->connection->convertToPHPValue($row['content'], Types::JSON));
        $createdAt = $this->connection->convertToPHPValue($row['created_at'], Types::DATETIME_IMMUTABLE);
        \assert($createdAt instanceof \DateTimeImmutable);

        if (ConversationVault::isSealed($content)) {
            $account = $this->vault->closes() ? $owner() : null;
            $opened = $this->vault->openValue($content, $account);

            if (null === $opened) {
                return ConversationMessage::closed((string) $row['id'], (string) $row['conversation'], (int) $row['position'], MessageRole::from((string) $row['role']), $createdAt);
            }

            $data = null === $row['data'] ? null : $this->vault->openValue($this->connection->convertToPHPValue($row['data'], Types::JSON), $account);

            return new ConversationMessage((string) $row['id'], (string) $row['conversation'], (int) $row['position'], MessageRole::from((string) $row['role']), (null === $data ? [] : ['data' => $data]) + self::map($opened), $createdAt);
        }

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

        $owner = $this->owner($conversation);

        foreach ($this->connection->fetchAllAssociative('SELECT message, place, data FROM '.self::ATTACHMENTS.' WHERE conversation = ? AND message IN (?)', [$conversation, array_values($ids)], [1 => ArrayParameterType::STRING]) as $row) {
            [$place, $bytes] = $this->file($row, $owner);

            if (null !== $bytes) {
                $stored[(string) $row['message']][$place] = $bytes;
            }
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
     * @param array<string, string> $unopened ce que la base garde fermé et qui ne s'ouvre pas, à y laisser tel quel
     *
     * @return array<string, mixed>
     */
    private function changing(Conversation $conversation, array $unopened = []): array
    {
        $columns = [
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
            'title_source' => $conversation->titleSource?->value,
        ];

        if (!$this->vault->closes() && [] === $unopened) {
            return $columns;
        }

        $sealed = $unopened;

        if ($this->vault->closes()) {
            foreach (['title' => $conversation->title, 'summary' => $conversation->summary, 'doing' => $conversation->doing, 'failure' => $conversation->failure] as $field => $text) {
                if (null !== $text && '' !== $text && !isset($sealed[$field])) {
                    $sealed[$field] = $this->vault->seal($text, $conversation->account);
                }
            }

            if (null !== $conversation->paused) {
                $sealed['paused'] = $this->vault->sealValue($conversation->paused, $conversation->account)[ConversationVault::SEALED];
            }
        }

        foreach (array_keys($sealed) as $field) {
            $columns[$field] = 'title' === $field ? '' : null;
        }

        return ['paused' => [ConversationVault::SEALED => $sealed] + (null === $columns['paused'] ? [] : ['paused' => $columns['paused']])] + $columns;
    }

    /**
     * Le nom et le résumé que la base garde fermés et qui ne s'ouvrent pas, quand le fil n'en a que la
     * phrase qui le dit : l'écrire à leur place les perdrait, et la clé peut revenir.
     *
     * @return array<string, string>
     */
    private function unopened(Conversation $conversation): array
    {
        $told = array_filter(['title' => Conversation::UNREADABLE_TITLE === $conversation->title, 'summary' => Conversation::UNREADABLE_SUMMARY === $conversation->summary]);

        if ([] === $told) {
            return [];
        }

        $paused = $this->connection->fetchOne('SELECT paused FROM '.self::TABLE.' WHERE id = ?', [$conversation->id]);

        return array_filter(array_intersect_key($this->sealedFields(\is_string($paused) ? $paused : null) ?? [], $told), fn (string $sealed): bool => null === $this->vault->open($sealed, $conversation->account));
    }

    /**
     * Ce que la colonne `paused` garde fermé d'un fil, par champ ; nul pour un fil écrit en clair.
     *
     * @return array<string, string>|null
     */
    private function sealedFields(?string $paused): ?array
    {
        $kept = null === $paused ? null : $this->connection->convertToPHPValue($paused, Types::JSON);
        $sealed = \is_array($kept) ? $kept[ConversationVault::SEALED] ?? null : null;

        return \is_array($sealed) ? array_filter(self::map($sealed), \is_string(...)) : null;
    }

    /**
     * Une colonne JSON lue comme un texte.
     */
    private function asText(string $column): string
    {
        return \sprintf('CAST(%s AS %s)', $column, $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? 'CHAR' : 'TEXT');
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
            ->select('id', 'account', 'subject', 'purpose', 'title', 'created_at', 'last_active_at', 'trashed_at', 'summary', 'summary_through', 'doing', 'doing_since', 'paused', 'pace', 'unread_since', 'failure', 'main', 'title_source')
            ->from(self::TABLE);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function conversation(array $row): Conversation
    {
        $date = fn (mixed $value): ?\DateTimeImmutable => null === $value ? null : self::date($this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE));
        $paused = null === $row['paused'] ? null : self::map($this->connection->convertToPHPValue($row['paused'], Types::JSON));
        $account = null === $row['account'] ? null : (string) $row['account'];
        $sealed = null === $row['paused'] ? null : $this->sealedFields((string) $row['paused']);
        $text = fn (string $field, ?string $unreadable = null): ?string => match (true) {
            isset($sealed[$field]) => $this->vault->open($sealed[$field], $account) ?? $unreadable,
            null === $row[$field] => null,
            default => (string) $row[$field],
        };

        if (null !== $sealed) {
            // Un accord qui ne s'ouvre pas ne se donne plus : le fil n'attend rien.
            $paused = isset($sealed['paused']) ? $this->vault->openValue([ConversationVault::SEALED => $sealed['paused']], $account) : ($paused['paused'] ?? null);
            $paused = \is_array($paused) ? self::map($paused) : null;
        }

        $createdAt = $date($row['created_at']);
        $lastActiveAt = $date($row['last_active_at']);
        \assert(null !== $createdAt && null !== $lastActiveAt);

        return new Conversation(
            (string) $row['id'],
            $account,
            null === $row['subject'] ? null : (string) $row['subject'],
            (string) $row['purpose'],
            mb_substr((string) $text('title', Conversation::UNREADABLE_TITLE), 0, Conversation::TITLE_LENGTH),
            $createdAt,
            $lastActiveAt,
            $date($row['trashed_at']),
            $text('summary', Conversation::UNREADABLE_SUMMARY),
            null === $row['summary_through'] ? null : (int) $row['summary_through'],
            $text('doing'),
            $date($row['doing_since']),
            $paused,
            null === $row['pace'] ? null : (string) $row['pace'],
            $date($row['unread_since']),
            $text('failure'),
            null !== $row['main'] && (bool) $row['main'],
            null === $row['title_source'] ? null : TitleSource::tryFrom((string) $row['title_source']),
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
