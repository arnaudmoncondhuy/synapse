<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Les versions des réglages en base, dans la table que décrit la correspondance Doctrine du
 * paquet.
 *
 * La version en vigueur est lue une fois par requête, ou par message dans un worker, puis gardée
 * jusqu'à la remise à zéro des services : un réglage enregistré vaut dès la requête suivante.
 */
final class DoctrineSettingsStore implements SettingsStore, ResetInterface
{
    public const string TABLE = 'synapse_settings_version';

    private ?SettingsVersion $current = null;

    private bool $loaded = false;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function current(): ?SettingsVersion
    {
        if (!$this->loaded) {
            $this->current = $this->history(1)[0] ?? null;
            $this->loaded = true;
        }

        return $this->current;
    }

    public function add(SettingsVersion $version): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $version->id,
            'saved_at' => $version->savedAt,
            'author' => $version->author,
            'note' => $version->note,
            'document' => $version->document,
        ], [
            'saved_at' => Types::DATETIME_IMMUTABLE,
            'document' => Types::JSON,
        ]);

        $this->current = $version;
        $this->loaded = true;
    }

    public function history(int $limit = 50): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'saved_at', 'author', 'note', 'document')
            ->from(self::TABLE)
            ->orderBy('saved_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults($limit)
            ->fetchAllAssociative();

        $connection = $this->connection;

        return array_values(array_map(static function (array $row) use ($connection): SettingsVersion {
            /** @var array<string, mixed> $document */
            $document = $connection->convertToPHPValue($row['document'], Types::JSON);
            $savedAt = $connection->convertToPHPValue($row['saved_at'], Types::DATETIME_IMMUTABLE);
            \assert($savedAt instanceof \DateTimeImmutable);

            return new SettingsVersion(
                (string) $row['id'],
                $savedAt,
                (string) $row['author'],
                null === $row['note'] ? null : (string) $row['note'],
                $document,
            );
        }, $rows));
    }

    public function reset(): void
    {
        $this->current = null;
        $this->loaded = false;
    }
}
