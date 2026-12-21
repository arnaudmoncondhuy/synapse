<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Burst;
use ArnaudMoncondhuy\Synapse\Bursts;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * Les rafales en base, dans la table que décrit la correspondance Doctrine du paquet. Passer est
 * une seule écriture conditionnelle : de deux processus qui tiennent le même ticket, un seul fait
 * le travail.
 */
final readonly class DoctrineBursts implements Bursts
{
    public const string TABLE = 'synapse_burst';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function note(string $key, \DateTimeImmutable $at): string
    {
        $ticket = Uuid::v7()->toRfc4122();
        $values = ['ticket' => $ticket, 'requested_at' => self::local($at)];
        $types = ['requested_at' => Types::DATETIME_IMMUTABLE, 'started_at' => Types::DATETIME_IMMUTABLE];

        if (0 < $this->connection->update(self::TABLE, $values, ['burst_key' => $key], $types)) {
            return $ticket;
        }

        try {
            $this->connection->insert(self::TABLE, ['burst_key' => $key, 'started_at' => self::local($at)] + $values, $types);
        } catch (UniqueConstraintViolationException) {
            $this->connection->update(self::TABLE, $values, ['burst_key' => $key], $types);
        }

        return $ticket;
    }

    public function pass(string $key, string $ticket, \DateTimeImmutable $now, ?int $longest = null): bool
    {
        if (1 === (int) $this->connection->delete(self::TABLE, ['burst_key' => $key, 'ticket' => $ticket])) {
            return true;
        }

        if (null === $longest) {
            return false;
        }

        return 1 === (int) $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET started_at = :now WHERE burst_key = :key AND started_at <= :since',
            ['now' => self::local($now), 'key' => $key, 'since' => self::local($now->modify(\sprintf('-%d seconds', $longest)))],
            ['now' => Types::DATETIME_IMMUTABLE, 'since' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function get(string $key): ?Burst
    {
        $row = $this->connection->createQueryBuilder()
            ->select('burst_key', 'ticket', 'started_at', 'requested_at')
            ->from(self::TABLE)
            ->where('burst_key = :key')
            ->setParameter('key', $key)
            ->fetchAssociative();

        if (false === $row) {
            return null;
        }

        $started = $this->connection->convertToPHPValue($row['started_at'], Types::DATETIME_IMMUTABLE);
        $requested = $this->connection->convertToPHPValue($row['requested_at'], Types::DATETIME_IMMUTABLE);
        \assert($started instanceof \DateTimeImmutable && $requested instanceof \DateTimeImmutable);

        return new Burst((string) $row['burst_key'], (string) $row['ticket'], $started, $requested);
    }

    /**
     * Un moment dans le fuseau de PHP, celui dans lequel la base le relira.
     */
    private static function local(\DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
