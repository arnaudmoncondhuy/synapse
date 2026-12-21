<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\Initiatives;
use ArnaudMoncondhuy\Synapse\WakeGesture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/**
 * Le journal des initiatives en base, dans la table que décrit la correspondance Doctrine du
 * paquet.
 */
final readonly class DoctrineInitiatives implements Initiatives
{
    public const string TABLE = 'synapse_initiative';

    private const array COLUMNS = ['id', 'wake', 'account', 'at', 'outcome', 'said', 'reason', 'run', 'moment', 'worth', 'triage', 'urgent', 'gesture', 'seen', 'made'];

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function add(Initiative $initiative): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $initiative->id,
            'wake' => $initiative->wake,
            'account' => $initiative->account,
            'at' => $initiative->at,
            'outcome' => $initiative->outcome->value,
            'said' => $initiative->said,
            'reason' => $initiative->reason,
            'run' => $initiative->run,
            'moment' => $initiative->moment,
            'worth' => $initiative->worth,
            'triage' => null === $initiative->triage ? null : mb_substr($initiative->triage, 0, Initiative::REASON_LENGTH),
            'urgent' => $initiative->urgent,
            'gesture' => $initiative->gesture?->value,
            'seen' => $initiative->seen,
            'made' => [] === $initiative->made ? null : $initiative->made,
        ], [
            'at' => Types::DATETIME_IMMUTABLE,
            'worth' => Types::BOOLEAN,
            'urgent' => Types::BOOLEAN,
            'made' => Types::JSON,
        ]);
    }

    public function lastOf(string $wake, string $account): ?\DateTimeImmutable
    {
        $at = $this->connection->createQueryBuilder()
            ->select('MAX(at)')
            ->from(self::TABLE)
            ->where('wake = :wake')
            ->andWhere('account = :account')
            ->setParameter('wake', $wake)
            ->setParameter('account', $account)
            ->fetchOne();
        $last = null === $at || false === $at ? null : $this->connection->convertToPHPValue($at, Types::DATETIME_IMMUTABLE);

        return $last instanceof \DateTimeImmutable ? $last : null;
    }

    public function of(string $account, int $limit = 100): array
    {
        return $this->read($this->select()
            ->where('account = :account')
            ->setParameter('account', $account)
            ->setMaxResults(max(1, $limit)));
    }

    public function since(string $account, \DateTimeImmutable $since, ?string $wake = null): array
    {
        $query = $this->select()
            ->where('account = :account')
            ->andWhere('at >= :since')
            ->setParameter('account', $account)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE);

        if (null !== $wake) {
            $query->andWhere('wake = :wake')->setParameter('wake', $wake);
        }

        return $this->read($query);
    }

    public function lastLooked(string $wake, string $account): ?Initiative
    {
        return $this->read($this->select()
            ->where('wake = :wake')
            ->andWhere('account = :account')
            ->andWhere('worth IS NOT NULL')
            ->setParameter('wake', $wake)
            ->setParameter('account', $account)
            ->setMaxResults(1))[0] ?? null;
    }

    public function lastSeen(string $wake, string $account): ?Initiative
    {
        return $this->read($this->select()
            ->where('wake = :wake')
            ->andWhere('account = :account')
            ->andWhere('seen IS NOT NULL')
            ->setParameter('wake', $wake)
            ->setParameter('account', $account)
            ->setMaxResults(1))[0] ?? null;
    }

    private function select(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from(self::TABLE)
            ->orderBy('at', 'DESC')
            ->addOrderBy('id', 'DESC');
    }

    /**
     * @return list<Initiative>
     */
    private function read(QueryBuilder $query): array
    {
        $connection = $this->connection;

        return array_values(array_map(static function (array $row) use ($connection): Initiative {
            $at = $connection->convertToPHPValue($row['at'], Types::DATETIME_IMMUTABLE);
            \assert($at instanceof \DateTimeImmutable);
            $made = null === $row['made'] ? [] : $connection->convertToPHPValue($row['made'], Types::JSON);
            $text = static fn (mixed $value): ?string => null === $value ? null : (string) $value;
            $flag = static fn (mixed $value): ?bool => null === $value ? null : (bool) $connection->convertToPHPValue($value, Types::BOOLEAN);

            return new Initiative(
                (string) $row['id'],
                (string) $row['wake'],
                (string) $row['account'],
                $at,
                InitiativeOutcome::from((string) $row['outcome']),
                $text($row['said']),
                $text($row['reason']),
                $text($row['run']),
                $text($row['moment']),
                $flag($row['worth']),
                $text($row['triage']),
                $flag($row['urgent']),
                null === $row['gesture'] ? null : WakeGesture::tryFrom((string) $row['gesture']),
                $text($row['seen']),
                \is_array($made) ? array_values(array_map(strval(...), array_filter($made, \is_scalar(...)))) : [],
            );
        }, $query->fetchAllAssociative()));
    }
}
