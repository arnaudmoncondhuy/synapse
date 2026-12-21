<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\ModelRest;
use ArnaudMoncondhuy\Synapse\ModelRests;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Les comptes d'échecs en base, dans la table que décrit la correspondance Doctrine du paquet :
 * une ligne par modèle qui a échoué depuis sa dernière réussite.
 */
final readonly class DoctrineModelRests implements ModelRests
{
    public const string TABLE = 'synapse_model_rest';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function all(): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('model', 'failures', 'reason', 'last_failed_at', 'rests_until')
            ->from(self::TABLE)
            ->fetchAllAssociative();
        $rests = [];

        foreach ($rows as $row) {
            $rest = $this->restOf($row);

            if (null !== $rest) {
                $rests[$rest->model] = $rest;
            }
        }

        return $rests;
    }

    public function failed(string $model, ProviderFailure $reason, \DateTimeImmutable $at, \Closure $pause): ModelRest
    {
        return $this->connection->transactional(static function (Connection $connection) use ($model, $reason, $at, $pause): ModelRest {
            $known = $connection->createQueryBuilder()
                ->select('failures')
                ->from(self::TABLE)
                ->where('model = :model')
                ->setParameter('model', $model)
                ->fetchOne();
            $failures = (false === $known ? 0 : (int) $known) + 1;
            $interval = $pause($failures);
            $rest = new ModelRest($model, $failures, $reason, $at, null === $interval ? null : $at->add($interval));
            $values = ['failures' => $failures, 'reason' => $reason->value, 'last_failed_at' => $at, 'rests_until' => $rest->until];
            $types = ['last_failed_at' => Types::DATETIME_IMMUTABLE, 'rests_until' => Types::DATETIME_IMMUTABLE];

            if (false === $known) {
                $connection->insert(self::TABLE, ['model' => $model] + $values, $types);
            } else {
                $connection->update(self::TABLE, $values, ['model' => $model], $types);
            }

            return $rest;
        });
    }

    public function succeeded(string $model): void
    {
        $this->connection->delete(self::TABLE, ['model' => $model]);
    }

    public function claimTrial(string $model, \DateTimeImmutable $now, \DateTimeImmutable $hold): bool
    {
        return 1 === (int) $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET rests_until = :hold WHERE model = :model AND rests_until IS NOT NULL AND rests_until <= :now',
            ['hold' => $hold, 'model' => $model, 'now' => $now],
            ['hold' => Types::DATETIME_IMMUTABLE, 'now' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function release(string $model, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET rests_until = :now WHERE model = :model AND rests_until IS NOT NULL',
            ['now' => $now, 'model' => $model],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function restOf(array $row): ?ModelRest
    {
        $reason = ProviderFailure::tryFrom((string) $row['reason']);
        $last = $this->connection->convertToPHPValue($row['last_failed_at'], Types::DATETIME_IMMUTABLE);
        $until = null === $row['rests_until'] ? null : $this->connection->convertToPHPValue($row['rests_until'], Types::DATETIME_IMMUTABLE);

        if (null === $reason || !$last instanceof \DateTimeImmutable) {
            return null;
        }

        return new ModelRest((string) $row['model'], (int) $row['failures'], $reason, $last, $until instanceof \DateTimeImmutable ? $until : null);
    }
}
