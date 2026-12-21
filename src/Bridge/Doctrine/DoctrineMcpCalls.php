<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\McpCall;
use ArnaudMoncondhuy\Synapse\McpCalls;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Les appels MCP, reçus et faits, en base, dans la table que décrit la correspondance
 * Doctrine du paquet.
 */
final readonly class DoctrineMcpCalls implements McpCalls
{
    public const string TABLE = 'synapse_mcp_call';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function add(McpCall $call): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $call->id,
            'called_at' => $call->calledAt,
            'tool' => mb_substr($call->tool, 0, 64),
            'account' => null === $call->account ? null : mb_substr($call->account, 0, 190),
            'parameters' => $call->parameters,
            'duration_ms' => $call->durationMs,
            'outcome' => $call->outcome,
            'server' => null === $call->server ? null : mb_substr($call->server, 0, 64),
        ], [
            'called_at' => Types::DATETIME_IMMUTABLE,
            'parameters' => Types::JSON,
        ]);
    }

    public function latest(int $limit = 50): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'called_at', 'tool', 'account', 'parameters', 'duration_ms', 'outcome', 'server')
            ->from(self::TABLE)
            ->orderBy('called_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults($limit)
            ->fetchAllAssociative();

        $connection = $this->connection;

        return array_values(array_map(static function (array $row) use ($connection): McpCall {
            $calledAt = $connection->convertToPHPValue($row['called_at'], Types::DATETIME_IMMUTABLE);
            \assert($calledAt instanceof \DateTimeImmutable);
            $parameters = $connection->convertToPHPValue($row['parameters'], Types::JSON);
            $outcome = (string) $row['outcome'];

            return new McpCall(
                (string) $row['id'],
                $calledAt,
                (string) $row['tool'],
                null === $row['account'] ? null : (string) $row['account'],
                \is_array($parameters) ? array_values(array_map(strval(...), $parameters)) : [],
                (int) $row['duration_ms'],
                \in_array($outcome, [McpCall::DONE, McpCall::REFUSED], true) ? $outcome : McpCall::FAILED,
                null === $row['server'] ? null : (string) $row['server'],
            );
        }, $rows));
    }

    public function countSince(string $account, \DateTimeImmutable $since): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from(self::TABLE)
            ->where('account = :account')
            ->andWhere('called_at >= :since')
            ->andWhere('outcome <> :refused')
            ->andWhere('server IS NULL')
            ->setParameter('account', $account)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->setParameter('refused', McpCall::REFUSED)
            ->fetchOne();
    }
}
