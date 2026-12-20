<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\TaskPass;
use ArnaudMoncondhuy\Synapse\TaskPasses;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * Les passages des tâches déclarées en base : la contrainte d'unicité sur la tâche et l'heure
 * prévue fait que seul le premier passage qui l'écrit la fait partir.
 */
final readonly class DoctrineTaskPasses implements TaskPasses
{
    public const string TABLE = 'synapse_task_pass';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function claim(string $task, \DateTimeImmutable $slot, \DateTimeImmutable $at): bool
    {
        try {
            $this->connection->insert(self::TABLE, [
                'id' => Uuid::v7()->toRfc4122(),
                'task' => $task,
                'slot' => self::local($slot),
                'at' => self::local($at),
                'succeeded' => null,
            ], ['slot' => Types::DATETIME_IMMUTABLE, 'at' => Types::DATETIME_IMMUTABLE, 'succeeded' => Types::BOOLEAN]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function finish(string $task, \DateTimeImmutable $slot, bool $succeeded): void
    {
        $this->connection->update(self::TABLE, ['succeeded' => $succeeded], ['task' => $task, 'slot' => self::local($slot)], ['succeeded' => Types::BOOLEAN, 'slot' => Types::DATETIME_IMMUTABLE]);
    }

    public function last(string $task): ?TaskPass
    {
        $row = $this->connection->createQueryBuilder()
            ->select('id', 'task', 'slot', 'at', 'succeeded')
            ->from(self::TABLE)
            ->where('task = :task')
            ->setParameter('task', $task)
            ->orderBy('slot', 'DESC')
            ->setMaxResults(1)
            ->fetchAssociative();

        if (false === $row) {
            return null;
        }

        $slot = $this->connection->convertToPHPValue($row['slot'], Types::DATETIME_IMMUTABLE);
        $at = $this->connection->convertToPHPValue($row['at'], Types::DATETIME_IMMUTABLE);
        \assert($slot instanceof \DateTimeImmutable && $at instanceof \DateTimeImmutable);

        return new TaskPass((string) $row['id'], (string) $row['task'], $slot, $at, null === $row['succeeded'] ? null : (bool) $this->connection->convertToPHPValue($row['succeeded'], Types::BOOLEAN));
    }

    private static function local(\DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
