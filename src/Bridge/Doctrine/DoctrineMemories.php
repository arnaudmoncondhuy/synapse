<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Memories;
use ArnaudMoncondhuy\Synapse\Memory;
use ArnaudMoncondhuy\Synapse\MemoryOrigin;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/**
 * Les notes de l'assistant en base, dans la table que décrit la correspondance Doctrine du paquet.
 */
final readonly class DoctrineMemories implements Memories
{
    public const string TABLE = 'synapse_memory';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function add(Memory $memory): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $memory->id,
            'scope' => $memory->scope->value,
            'account' => $memory->account,
            'subject' => $memory->subject,
            'text' => $memory->text,
            'origin' => $memory->origin->value,
            'author' => $memory->author,
            'at' => $memory->at,
        ], [
            'at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function recall(?string $account, ?string $subject, int $limit = Memory::RECALLED): array
    {
        if (null === $account && null === $subject) {
            return [];
        }

        $query = $this->select();
        $either = [];

        if (null !== $account) {
            $either[] = $query->expr()->and('scope = :person', 'account = :account');
            $query->setParameter('person', MemoryScope::Person->value)->setParameter('account', $account);
        }

        if (null !== $subject) {
            $either[] = $query->expr()->and('scope = :subjectScope', 'subject = :subject');
            $query->setParameter('subjectScope', MemoryScope::Subject->value)->setParameter('subject', $subject);
        }

        return $this->rows($query->where($query->expr()->or(...$either))->setMaxResults(max(1, $limit)));
    }

    public function of(string $account): array
    {
        $query = $this->select();

        return $this->rows($query
            ->where($query->expr()->or(
                $query->expr()->and('scope = :person', 'account = :account'),
                $query->expr()->and('scope = :subjectScope', 'author = :account'),
            ))
            ->setParameter('person', MemoryScope::Person->value)
            ->setParameter('subjectScope', MemoryScope::Subject->value)
            ->setParameter('account', $account));
    }

    public function forget(string $id, string $account): bool
    {
        $query = $this->connection->createQueryBuilder();

        return $query->delete(self::TABLE)
            ->where('id = :id')
            ->andWhere($query->expr()->or(
                $query->expr()->and('scope = :person', 'account = :account'),
                $query->expr()->and('scope = :subjectScope', 'author = :account'),
            ))
            ->setParameter('id', $id)
            ->setParameter('person', MemoryScope::Person->value)
            ->setParameter('subjectScope', MemoryScope::Subject->value)
            ->setParameter('account', $account)
            ->executeStatement() > 0;
    }

    private function select(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('id', 'scope', 'account', 'subject', 'text', 'origin', 'author', 'at')
            ->from(self::TABLE)
            ->orderBy('at', 'DESC')
            ->addOrderBy('id', 'DESC');
    }

    /**
     * @return list<Memory>
     */
    private function rows(QueryBuilder $query): array
    {
        $connection = $this->connection;

        return array_values(array_map(static function (array $row) use ($connection): Memory {
            $at = $connection->convertToPHPValue($row['at'], Types::DATETIME_IMMUTABLE);
            \assert($at instanceof \DateTimeImmutable);

            return new Memory(
                (string) $row['id'],
                MemoryScope::from((string) $row['scope']),
                null === $row['account'] ? null : (string) $row['account'],
                null === $row['subject'] ? null : (string) $row['subject'],
                (string) $row['text'],
                MemoryOrigin::from((string) $row['origin']),
                null === $row['author'] ? null : (string) $row['author'],
                $at,
            );
        }, $query->fetchAllAssociative()));
    }
}
