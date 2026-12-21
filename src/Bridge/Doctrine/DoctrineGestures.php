<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\GestureMade;
use ArnaudMoncondhuy\Synapse\Gestures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Les gestes comptés en base, dans la table que décrit la correspondance Doctrine du paquet : une
 * ligne par geste fait.
 */
final readonly class DoctrineGestures implements Gestures
{
    public const string TABLE = 'synapse_gesture';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function add(GestureMade $gesture): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $gesture->id,
            'gesture' => mb_substr($gesture->gesture, 0, 64),
            'account' => null === $gesture->account ? null : mb_substr($gesture->account, 0, 190),
            'done_at' => $gesture->doneAt,
        ], [
            'done_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function countSince(string $gesture, ?string $account, \DateTimeImmutable $since): int
    {
        $query = $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from(self::TABLE)
            ->where('gesture = :gesture')
            ->andWhere('done_at >= :since')
            ->setParameter('gesture', $gesture)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE);

        if (null === $account) {
            $query->andWhere('account IS NULL');
        } else {
            $query->andWhere('account = :account')->setParameter('account', $account);
        }

        return (int) $query->fetchOne();
    }

    public function countsSince(string $gesture, \DateTimeImmutable $since): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('account', 'COUNT(*) AS made')
            ->from(self::TABLE)
            ->where('gesture = :gesture')
            ->andWhere('done_at >= :since')
            ->groupBy('account')
            ->setParameter('gesture', $gesture)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->fetchAllAssociative();
        $counts = [];

        foreach ($rows as $row) {
            $counts[null === $row['account'] ? '' : (string) $row['account']] = (int) $row['made'];
        }

        return $counts;
    }
}
