<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\AddedServer;
use ArnaudMoncondhuy\Synapse\AddedServers;
use ArnaudMoncondhuy\Synapse\AddedServerState;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddressGuard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * Les serveurs MCP ajoutés par les personnes, en base, dans la table que décrit la correspondance
 * Doctrine du paquet. Chaque requête porte le compte.
 */
final readonly class DoctrineAddedServers implements AddedServers
{
    public const string TABLE = 'synapse_added_server';

    private const array COLUMNS = ['id', 'account', 'slug', 'title', 'address', 'state', 'sealed', 'created_at', 'connected_at'];

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function of(string $account): array
    {
        return array_values(array_map($this->server(...), $this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from(self::TABLE)
            ->where('account = :account')
            ->setParameter('account', $account)
            ->orderBy('created_at', 'ASC')
            ->addOrderBy('id', 'ASC')
            ->fetchAllAssociative()));
    }

    public function find(string $account, string $id): ?AddedServer
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $row = $this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from(self::TABLE)
            ->where('id = :id')
            ->andWhere('account = :account')
            ->setParameter('id', $id)
            ->setParameter('account', $account)
            ->fetchAssociative();

        return false === $row ? null : $this->server($row);
    }

    public function add(AddedServer $server): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $server->id,
            'account' => $server->account,
            'slug' => $server->slug,
            'title' => $server->title,
            'address' => $server->address,
            'state' => $server->state->value,
            'sealed' => $server->sealed,
            'created_at' => $server->createdAt,
            'connected_at' => $server->connectedAt,
        ], ['created_at' => Types::DATETIME_IMMUTABLE, 'connected_at' => Types::DATETIME_IMMUTABLE]);
    }

    public function update(AddedServer $server): void
    {
        $this->connection->update(self::TABLE, [
            'address' => AddressGuard::shown($server->address),
            'state' => $server->state->value,
            'sealed' => $server->sealed,
            'connected_at' => $server->connectedAt,
        ], ['id' => $server->id, 'account' => $server->account], ['connected_at' => Types::DATETIME_IMMUTABLE]);
    }

    public function remove(string $account, string $id): bool
    {
        return Uuid::isValid($id) && 1 === (int) $this->connection->delete(self::TABLE, ['id' => $id, 'account' => $account]);
    }

    /**
     * La ligne se retient jusqu'à la fin de la transaction : écrire la même valeur suffit, dans toute
     * base, et passe avant toute lecture.
     */
    public function locked(string $account, string $id, \Closure $work): mixed
    {
        return $this->connection->transactional(function () use ($account, $id, $work): mixed {
            $this->connection->executeStatement('UPDATE '.self::TABLE.' SET id = id WHERE id = ? AND account = ?', [$id, $account]);

            return $work();
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    private function server(array $row): AddedServer
    {
        return new AddedServer(
            (string) $row['id'],
            (string) $row['account'],
            (string) $row['slug'],
            (string) $row['title'],
            (string) $row['address'],
            AddedServerState::from((string) $row['state']),
            (string) $row['sealed'],
            $this->connection->convertToPHPValue($row['created_at'], Types::DATETIME_IMMUTABLE),
            $this->connection->convertToPHPValue($row['connected_at'], Types::DATETIME_IMMUTABLE),
        );
    }
}
