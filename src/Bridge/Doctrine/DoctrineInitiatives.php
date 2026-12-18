<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\Initiatives;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Le journal des initiatives en base, dans la table que décrit la correspondance Doctrine du
 * paquet.
 */
final readonly class DoctrineInitiatives implements Initiatives
{
    public const string TABLE = 'synapse_initiative';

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
        ], [
            'at' => Types::DATETIME_IMMUTABLE,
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
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'wake', 'account', 'at', 'outcome', 'said', 'reason', 'run')
            ->from(self::TABLE)
            ->where('account = :account')
            ->setParameter('account', $account)
            ->orderBy('at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults(max(1, $limit))
            ->fetchAllAssociative();
        $connection = $this->connection;

        return array_values(array_map(static function (array $row) use ($connection): Initiative {
            $at = $connection->convertToPHPValue($row['at'], Types::DATETIME_IMMUTABLE);
            \assert($at instanceof \DateTimeImmutable);

            return new Initiative(
                (string) $row['id'],
                (string) $row['wake'],
                (string) $row['account'],
                $at,
                InitiativeOutcome::from((string) $row['outcome']),
                null === $row['said'] ? null : (string) $row['said'],
                null === $row['reason'] ? null : (string) $row['reason'],
                null === $row['run'] ? null : (string) $row['run'],
            );
        }, $rows));
    }
}
