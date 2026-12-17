<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\MissingReport;
use ArnaudMoncondhuy\Synapse\MissingReports;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Les signalements en base, dans la table que décrit la correspondance Doctrine du paquet.
 */
final readonly class DoctrineMissingReports implements MissingReports
{
    public const string TABLE = 'synapse_missing_report';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function add(MissingReport $report): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $report->id,
            'reported_at' => $report->reportedAt,
            'text' => $report->text,
            'purpose' => $report->purpose,
            'account' => $report->account,
            'run' => $report->run,
        ], [
            'reported_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function latest(int $limit = 50): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'reported_at', 'text', 'purpose', 'account', 'run')
            ->from(self::TABLE)
            ->orderBy('reported_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults($limit)
            ->fetchAllAssociative();

        $connection = $this->connection;

        return array_values(array_map(static function (array $row) use ($connection): MissingReport {
            $reportedAt = $connection->convertToPHPValue($row['reported_at'], Types::DATETIME_IMMUTABLE);
            \assert($reportedAt instanceof \DateTimeImmutable);

            return new MissingReport(
                (string) $row['id'],
                $reportedAt,
                (string) $row['text'],
                null === $row['purpose'] ? null : (string) $row['purpose'],
                null === $row['account'] ? null : (string) $row['account'],
                null === $row['run'] ? null : (string) $row['run'],
            );
        }, $rows));
    }
}
