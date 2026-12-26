<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\BriefReading;
use ArnaudMoncondhuy\Synapse\CallGroup;
use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CallTally;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/**
 * Le journal en base, dans la table que décrit la correspondance Doctrine du paquet.
 *
 * Il écrit par la connexion, sans passer par le gestionnaire d'entités : enregistrer un appel ne
 * doit pas emporter avec lui les changements que l'application a en cours et n'a pas encore
 * validés. L'étage, l'origine et les outils ne s'écrivent que pour un appel qui en a.
 */
final readonly class DoctrineCallLog implements CallLog
{
    public const string TABLE = 'synapse_model_call';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function record(CallRecord $record): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $record->id,
            'purpose' => $record->purpose,
            'role' => $record->role->value,
            'model' => $record->model,
            'region' => $record->region,
            'started_at' => $record->startedAt,
            'duration_ms' => $record->durationMs,
            'outcome' => $record->outcome->value,
            'input_tokens' => $record->inputTokens,
            'cache_read_tokens' => $record->cacheReadTokens,
            'cache_write_tokens' => $record->cacheWriteTokens,
            'output_tokens' => $record->outputTokens,
            'thinking_tokens' => $record->thinkingTokens,
            'searches' => $record->searches,
            'cost_micros' => $record->costMicros,
            'currency' => $record->currency->value,
            'reference_cost_micros' => $record->referenceCostMicros,
            'reference_currency' => $record->referenceCurrency->value,
            'error' => $record->error,
            'account' => $record->account,
            'subject' => $record->subject,
            'run' => $record->run,
        ] + array_filter([
            'stage' => $record->stage,
            'origin' => $record->origin,
            'origin_case' => $record->originCase,
            'origin_parent' => $record->originParent,
            'tools_offered' => $record->toolsOffered,
            'tools_called' => $record->toolsCalled,
            'brief' => $record->brief,
        ], static fn (mixed $value): bool => null !== $value), [
            'started_at' => Types::DATETIME_IMMUTABLE,
            'tools_offered' => Types::JSON,
            'tools_called' => Types::JSON,
            'brief' => Types::JSON,
        ]);
    }

    public function spentSince(\DateTimeImmutable $since, Currency $reference, ?Purpose $purpose = null): Money
    {
        $query = $this->connection->createQueryBuilder()
            ->select('COALESCE(SUM(reference_cost_micros), 0)')
            ->from(self::TABLE)
            ->where('started_at >= :since')
            ->andWhere('reference_currency = :reference')
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->setParameter('reference', $reference->value);

        if (null !== $purpose) {
            $query->andWhere('purpose = :purpose')->setParameter('purpose', (string) $purpose->value);
        }

        return new Money((int) $query->fetchOne(), $reference);
    }

    public function spentInRun(string $run, Currency $reference): Money
    {
        $spent = $this->connection->createQueryBuilder()
            ->select('COALESCE(SUM(reference_cost_micros), 0)')
            ->from(self::TABLE)
            ->where('run = :run')
            ->andWhere('reference_currency = :reference')
            ->setParameter('run', $run)
            ->setParameter('reference', $reference->value)
            ->fetchOne();

        return new Money((int) $spent, $reference);
    }

    public function tally(\DateTimeImmutable $since): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('started_at', 'purpose', 'model', 'region', 'outcome', 'error', 'reference_cost_micros', 'reference_currency', 'duration_ms')
            ->from(self::TABLE)
            ->where('started_at >= :since')
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->executeQuery()
            ->iterateAssociative();

        return CallTally::fold((static function (iterable $rows): \Generator {
            foreach ($rows as $row) {
                yield [
                    'started_at' => new \DateTimeImmutable((string) $row['started_at']),
                    'purpose' => (string) $row['purpose'],
                    'model' => (string) $row['model'],
                    'region' => null === $row['region'] ? null : (string) $row['region'],
                    'outcome' => Outcome::from((string) $row['outcome']),
                    'error' => null === $row['error'] ? null : (string) $row['error'],
                    'reference_cost_micros' => (int) $row['reference_cost_micros'],
                    'reference_currency' => Currency::from((string) $row['reference_currency']),
                    'duration_ms' => (int) $row['duration_ms'],
                ];
            }
        })($rows));
    }

    public function search(CallQuery $query, int $limit = 50, int $offset = 0): array
    {
        $rows = $this->where($this->connection->createQueryBuilder()->select('*')->from(self::TABLE), $query)
            ->orderBy('started_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults(max(1, $limit))
            ->setFirstResult(max(0, $offset))
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(self::recordOf(...), $rows);
    }

    public function count(CallQuery $query): int
    {
        return (int) $this->where($this->connection->createQueryBuilder()->select('COUNT(*)')->from(self::TABLE), $query)->fetchOne();
    }

    /**
     * Par compte, la base additionne. Pour le reste, les appels se relisent un à un, sans ce qu'ils
     * ne disent pas d'eux-mêmes : grouper par jour ou par heure ne s'écrit pas de la même façon
     * d'une base à l'autre.
     */
    public function breakdown(CallQuery $query, CallGrouping $by): array
    {
        if (CallGrouping::Account === $by) {
            return $this->breakdownByAccount($query);
        }

        $rows = $this->where($this->connection->createQueryBuilder()->select('*')->from(self::TABLE), $query)
            ->executeQuery()
            ->iterateAssociative();

        return CallGroup::fold((static function (iterable $rows): \Generator {
            foreach ($rows as $row) {
                yield self::recordOf($row);
            }
        })($rows), $by);
    }

    /**
     * @return list<CallGroup> la plus grosse dépense d'abord
     */
    private function breakdownByAccount(CallQuery $query): array
    {
        $rows = $this->where($this->connection->createQueryBuilder()
            ->select(
                "COALESCE(account, '') AS who",
                'reference_currency',
                'COUNT(*) AS calls',
                'SUM(CASE WHEN outcome = :answered THEN 0 ELSE 1 END) AS failed',
                'SUM(input_tokens + cache_read_tokens + cache_write_tokens) AS input',
                'SUM(output_tokens + thinking_tokens) AS output',
                'SUM(cache_read_tokens) AS cache_read',
                'SUM(reference_cost_micros) AS spent',
            )
            ->from(self::TABLE), $query)
            ->setParameter('answered', Outcome::Answered->value)
            ->groupBy("COALESCE(account, '')", 'reference_currency')
            ->executeQuery()
            ->fetchAllAssociative();

        $groups = array_map(static fn (array $row): CallGroup => new CallGroup(
            (string) $row['who'],
            (int) $row['calls'],
            (int) $row['failed'],
            (int) $row['input'],
            (int) $row['output'],
            new Money((int) $row['spent'], Currency::from((string) $row['reference_currency'])),
            (int) $row['cache_read'],
        ), $rows);
        usort($groups, static fn (CallGroup $a, CallGroup $b): int => [$b->spent->micros, $b->calls, $a->key] <=> [$a->spent->micros, $a->calls, $b->key]);

        return $groups;
    }

    public function get(string $id): ?CallRecord
    {
        $row = $this->connection->createQueryBuilder()
            ->select('*')
            ->from(self::TABLE)
            ->where('id = :id')
            ->setParameter('id', $id)
            ->fetchAssociative();

        return false === $row ? null : self::recordOf($row);
    }

    private function where(QueryBuilder $builder, CallQuery $query): QueryBuilder
    {
        if (null !== $query->purpose) {
            $builder->andWhere('purpose = :purpose')->setParameter('purpose', $query->purpose);
        }

        if (null !== $query->outcome) {
            $builder->andWhere('outcome = :outcome')->setParameter('outcome', $query->outcome->value);
        }

        if ($query->unsuccessful) {
            $builder->andWhere('outcome <> :answered')->setParameter('answered', Outcome::Answered->value);
        }

        if (null !== $query->since) {
            $builder->andWhere('started_at >= :since')->setParameter('since', $query->since, Types::DATETIME_IMMUTABLE);
        }

        if (null !== $query->until) {
            $builder->andWhere('started_at < :until')->setParameter('until', $query->until, Types::DATETIME_IMMUTABLE);
        }

        if (null !== $query->run) {
            $builder->andWhere('run = :run')->setParameter('run', $query->run);
        }

        if (null !== $query->model) {
            $builder->andWhere('model = :model')->setParameter('model', $query->model);
        }

        if (null !== $query->account) {
            $builder->andWhere('account = :account')->setParameter('account', $query->account);
        }

        if (null !== $query->stage) {
            $builder->andWhere('stage = :stage')->setParameter('stage', $query->stage);
        }

        return $builder;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordOf(array $row): CallRecord
    {
        $text = static fn (string $column): ?string => null === ($row[$column] ?? null) ? null : (string) $row[$column];

        return new CallRecord(
            (string) $row['id'],
            (string) $row['purpose'],
            Role::from((string) $row['role']),
            (string) $row['model'],
            $text('region'),
            new \DateTimeImmutable((string) $row['started_at']),
            (int) $row['duration_ms'],
            Outcome::from((string) $row['outcome']),
            (int) $row['input_tokens'],
            (int) $row['cache_read_tokens'],
            (int) $row['cache_write_tokens'],
            (int) $row['output_tokens'],
            (int) $row['thinking_tokens'],
            (int) $row['searches'],
            (int) $row['cost_micros'],
            Currency::from((string) $row['currency']),
            (int) $row['reference_cost_micros'],
            Currency::from((string) $row['reference_currency']),
            $text('error'),
            $text('account'),
            $text('subject'),
            $text('run'),
            $text('stage'),
            $text('origin'),
            $text('origin_case'),
            $text('origin_parent'),
            self::names($row['tools_offered'] ?? null),
            self::names($row['tools_called'] ?? null),
            self::brief($row['brief'] ?? null),
        );
    }

    /**
     * Une liste de noms gardée en JSON, ou nul quand la colonne est vide ou ne se lit pas.
     *
     * @return list<string>|null
     */
    private static function names(mixed $stored): ?array
    {
        $names = \is_string($stored) ? json_decode($stored, true) : $stored;

        return \is_array($names) ? array_values(array_map(strval(...), array_filter($names, is_scalar(...)))) : null;
    }

    /**
     * Ce qu'un appel a donné à lire, gardé en JSON, ou nul quand la colonne est vide ou ne se lit pas.
     *
     * @return array<mixed>|null
     */
    private static function brief(mixed $stored): ?array
    {
        $brief = \is_string($stored) ? json_decode($stored, true) : $stored;

        return null === BriefReading::fromArray($brief) || !\is_array($brief) ? null : $brief;
    }
}
