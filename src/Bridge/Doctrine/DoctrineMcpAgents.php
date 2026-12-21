<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\McpAgentAddress;
use ArnaudMoncondhuy\Synapse\McpAgents;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/**
 * Les passages des agents MCP en base, dans la table que décrit la correspondance Doctrine du
 * paquet.
 */
final readonly class DoctrineMcpAgents implements McpAgents
{
    public const string TABLE = 'synapse_mcp_agent_address';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function see(string $agent, string $address, ?string $account, \DateTimeImmutable $at): void
    {
        $types = ['last_seen_at' => Types::DATETIME_IMMUTABLE, 'first_seen_at' => Types::DATETIME_IMMUTABLE];
        $values = ['account' => $account, 'last_seen_at' => self::local($at)];

        if (0 < $this->connection->update(self::TABLE, $values, ['agent' => $agent, 'address' => $address], $types)) {
            return;
        }

        try {
            $this->connection->insert(self::TABLE, ['agent' => $agent, 'address' => $address, 'first_seen_at' => self::local($at)] + $values, $types);
        } catch (UniqueConstraintViolationException) {
            $this->connection->update(self::TABLE, $values, ['agent' => $agent, 'address' => $address], $types);
        }
    }

    public function addresses(string $agent, \DateTimeImmutable $since): array
    {
        return $this->rows($this->select()
            ->where('agent = :agent')
            ->andWhere('last_seen_at >= :since')
            ->setParameter('agent', $agent)
            ->setParameter('since', self::local($since), Types::DATETIME_IMMUTABLE)
            ->orderBy('last_seen_at', 'DESC')
            ->addOrderBy('address', 'ASC'));
    }

    public function latest(): array
    {
        $latest = [];

        foreach ($this->rows($this->select()->orderBy('last_seen_at', 'DESC')->addOrderBy('address', 'ASC')) as $seen) {
            $latest[$seen->agent] ??= $seen;
        }

        return array_values($latest);
    }

    public function forget(\DateTimeImmutable $before): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM '.self::TABLE.' WHERE last_seen_at < :before',
            ['before' => self::local($before)],
            ['before' => Types::DATETIME_IMMUTABLE],
        );
    }

    private function select(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('agent', 'address', 'account', 'first_seen_at', 'last_seen_at')
            ->from(self::TABLE);
    }

    /**
     * @return list<McpAgentAddress>
     */
    private function rows(QueryBuilder $query): array
    {
        $rows = [];

        foreach ($query->fetchAllAssociative() as $row) {
            $first = $this->connection->convertToPHPValue($row['first_seen_at'], Types::DATETIME_IMMUTABLE);
            $last = $this->connection->convertToPHPValue($row['last_seen_at'], Types::DATETIME_IMMUTABLE);

            if ($first instanceof \DateTimeImmutable && $last instanceof \DateTimeImmutable) {
                $rows[] = new McpAgentAddress((string) $row['agent'], (string) $row['address'], null === $row['account'] ? null : (string) $row['account'], $first, $last);
            }
        }

        return $rows;
    }

    /**
     * Un moment dans le fuseau de PHP, celui dans lequel la base le relira.
     */
    private static function local(\DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
