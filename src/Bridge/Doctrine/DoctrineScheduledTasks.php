<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/**
 * Les tâches posées par l'assistant en base, dans la table que décrit la correspondance Doctrine
 * du paquet. Prendre une tâche est une seule mise à jour conditionnelle : de deux passages qui se
 * chevauchent, même sur deux serveurs, un seul la change.
 */
final readonly class DoctrineScheduledTasks implements ScheduledTasks
{
    public const string TABLE = 'synapse_scheduled_task';

    private const array COLUMNS = ['id', 'account', 'conversation', 'subject', 'purpose', 'title', 'instruction', 'repeat_every', 'next_at', 'state', 'created_at', 'run', 'passes', 'last_at', 'last_outcome', 'stopped_at', 'stopped_by'];

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function add(ScheduledTask $task): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $task->id,
            'account' => $task->account,
            'conversation' => $task->conversation,
            'subject' => $task->subject,
            'purpose' => $task->purpose,
            'title' => $task->title,
            'instruction' => $task->instruction,
            'repeat_every' => $task->every,
            'next_at' => self::local($task->nextAt),
            'state' => $task->state->value,
            'created_at' => self::local($task->createdAt),
            'run' => $task->run,
            'passes' => $task->passes,
            'last_at' => self::local($task->lastAt),
            'last_outcome' => $task->lastOutcome,
            'stopped_at' => self::local($task->stoppedAt),
            'stopped_by' => $task->stoppedBy,
        ], [
            'next_at' => Types::DATETIME_IMMUTABLE,
            'created_at' => Types::DATETIME_IMMUTABLE,
            'last_at' => Types::DATETIME_IMMUTABLE,
            'stopped_at' => Types::DATETIME_IMMUTABLE,
            'passes' => Types::INTEGER,
        ]);
    }

    public function find(string $id): ?ScheduledTask
    {
        $row = $this->select()->where('id = :id')->setParameter('id', $id)->fetchAssociative();

        return false === $row ? null : $this->task($row);
    }

    public function due(\DateTimeImmutable $now, int $limit = 50): array
    {
        return $this->tasks($this->select()
            ->where('state = :state')
            ->andWhere('next_at <= :now')
            ->setParameter('state', ScheduledTaskState::Active->value)
            ->setParameter('now', self::local($now), Types::DATETIME_IMMUTABLE)
            ->orderBy('next_at', 'ASC')
            ->addOrderBy('id', 'ASC')
            ->setMaxResults(max(1, $limit)));
    }

    public function claim(string $id, \DateTimeImmutable $due, ?\DateTimeImmutable $next, \DateTimeImmutable $now): bool
    {
        return 1 === (int) $this->connection->createQueryBuilder()
            ->update(self::TABLE)
            ->set('next_at', ':next')
            ->set('state', ':after')
            ->set('last_at', ':now')
            ->set('passes', 'passes + 1')
            ->where('id = :id')
            ->andWhere('state = :active')
            ->andWhere('next_at = :due')
            ->setParameter('next', self::local($next), Types::DATETIME_IMMUTABLE)
            ->setParameter('after', (null === $next ? ScheduledTaskState::Done : ScheduledTaskState::Active)->value)
            ->setParameter('now', self::local($now), Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $id)
            ->setParameter('active', ScheduledTaskState::Active->value)
            ->setParameter('due', self::local($due), Types::DATETIME_IMMUTABLE)
            ->executeStatement();
    }

    public function finish(string $id, InitiativeOutcome $outcome): void
    {
        $this->connection->update(self::TABLE, ['last_outcome' => $outcome->value], ['id' => $id]);
    }

    public function stop(string $id, string $by, \DateTimeImmutable $at, ?string $account = null): bool
    {
        $query = $this->connection->createQueryBuilder()
            ->update(self::TABLE)
            ->set('state', ':stopped')
            ->set('next_at', 'NULL')
            ->set('stopped_at', ':at')
            ->set('stopped_by', ':by')
            ->where('id = :id')
            ->andWhere('state = :active')
            ->setParameter('stopped', ScheduledTaskState::Stopped->value)
            ->setParameter('at', self::local($at), Types::DATETIME_IMMUTABLE)
            ->setParameter('by', mb_substr($by, 0, 190))
            ->setParameter('id', $id)
            ->setParameter('active', ScheduledTaskState::Active->value);

        if (null !== $account) {
            $query->andWhere('account = :account')->setParameter('account', $account);
        }

        return 1 === (int) $query->executeStatement();
    }

    public function latest(int $limit = 100): array
    {
        return $this->ranked(null, $limit);
    }

    public function of(string $account, int $limit = 100): array
    {
        return $this->ranked($account, $limit);
    }

    public function activeCount(string $account): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from(self::TABLE)
            ->where('account = :account')
            ->andWhere('state = :state')
            ->setParameter('account', $account)
            ->setParameter('state', ScheduledTaskState::Active->value)
            ->fetchOne();
    }

    public function postedSince(string $account, \DateTimeImmutable $since): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from(self::TABLE)
            ->where('account = :account')
            ->andWhere('created_at >= :since')
            ->setParameter('account', $account)
            ->setParameter('since', self::local($since), Types::DATETIME_IMMUTABLE)
            ->fetchOne();
    }

    /**
     * Celles en cours d'abord, par prochain passage, puis les autres, les plus récentes d'abord.
     *
     * @return list<ScheduledTask>
     */
    private function ranked(?string $account, int $limit): array
    {
        $limit = max(1, $limit);
        $mine = static fn (QueryBuilder $query): QueryBuilder => null === $account ? $query : $query->andWhere('account = :account')->setParameter('account', $account);
        $active = $this->tasks($mine($this->select()->where('state = :state')->setParameter('state', ScheduledTaskState::Active->value))->orderBy('next_at', 'ASC')->setMaxResults($limit));

        if (\count($active) >= $limit) {
            return $active;
        }

        return [...$active, ...$this->tasks($mine($this->select()->where('state <> :state')->setParameter('state', ScheduledTaskState::Active->value))->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults($limit - \count($active)))];
    }

    private function select(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()->select(...self::COLUMNS)->from(self::TABLE);
    }

    /**
     * @return list<ScheduledTask>
     */
    private function tasks(QueryBuilder $query): array
    {
        return array_values(array_map($this->task(...), $query->fetchAllAssociative()));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function task(array $row): ScheduledTask
    {
        $created = $this->date($row['created_at']);
        \assert($created instanceof \DateTimeImmutable);

        return new ScheduledTask(
            (string) $row['id'],
            (string) $row['account'],
            null === $row['conversation'] ? null : (string) $row['conversation'],
            null === $row['subject'] ? null : (string) $row['subject'],
            (string) $row['purpose'],
            (string) $row['title'],
            (string) $row['instruction'],
            null === $row['repeat_every'] ? null : (string) $row['repeat_every'],
            $this->date($row['next_at']),
            ScheduledTaskState::from((string) $row['state']),
            $created,
            null === $row['run'] ? null : (string) $row['run'],
            (int) $row['passes'],
            $this->date($row['last_at']),
            null === $row['last_outcome'] ? null : (string) $row['last_outcome'],
            $this->date($row['stopped_at']),
            null === $row['stopped_by'] ? null : (string) $row['stopped_by'],
        );
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        $date = null === $value ? null : $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

        return $date instanceof \DateTimeImmutable ? $date : null;
    }

    /**
     * Un moment dans le fuseau de PHP, celui dans lequel la base le relira.
     */
    private static function local(?\DateTimeImmutable $at): ?\DateTimeImmutable
    {
        return $at?->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
