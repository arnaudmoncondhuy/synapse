<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Entry;
use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\LeaseLost;
use ArnaudMoncondhuy\Synapse\Limit;
use ArnaudMoncondhuy\Synapse\Run;
use ArnaudMoncondhuy\Synapse\RunAlreadyStarted;
use ArnaudMoncondhuy\Synapse\RunStatus;
use ArnaudMoncondhuy\Synapse\Thread;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * Les fils, leurs travaux et leurs lignes, dans trois tables de la base de l'application.
 *
 * Le magasin parle à la connexion, jamais au gestionnaire d'entités : écrire une ligne du fil
 * ne doit pas enregistrer au passage ce qu'un outil de l'application a laissé en attente.
 */
final readonly class DbalThreadStore implements ThreadStore
{
    public const string THREADS = 'synapse_threads';
    public const string RUNS = 'synapse_runs';
    public const string ENTRIES = 'synapse_entries';

    private const array RUN_TYPES = [
        'actor_is_service' => Types::BOOLEAN,
        'created_at' => Types::DATETIME_IMMUTABLE,
        'started_at' => Types::DATETIME_IMMUTABLE,
        'ended_at' => Types::DATETIME_IMMUTABLE,
        'waits_until' => Types::DATETIME_IMMUTABLE,
    ];

    /**
     * @param ClockInterface $clock l'heure qu'il est, pour dater les lignes : celle de la machine, à défaut
     */
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    public function openThread(Thread $thread): void
    {
        $this->connection->insert(self::THREADS, [
            'id' => $thread->id,
            'agent' => $thread->agent,
            'subject' => $thread->subject,
            'owner' => $thread->owner,
            'created_at' => $thread->createdAt,
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);
    }

    public function thread(string $id): ?Thread
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::THREADS.' WHERE id = ?', [$id]);

        if (false === $row) {
            return null;
        }

        return new Thread(
            self::text($row['id']),
            self::text($row['agent']),
            self::nullableText($row['subject']),
            self::nullableText($row['owner']),
            $this->date($row['created_at']) ?? throw new \LogicException('Un fil sans date de création ne peut pas exister.'),
        );
    }

    public function createRun(Run $run): void
    {
        try {
            $this->connection->insert(self::RUNS, ['id' => $run->id] + self::valuesOf($run), self::RUN_TYPES);
        } catch (UniqueConstraintViolationException $duplicate) {
            if (null === $run->key) {
                throw $duplicate;
            }

            throw RunAlreadyStarted::of($run->agent, $run->key);
        }
    }

    public function run(string $id): ?Run
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::RUNS.' WHERE id = ?', [$id]);

        return false === $row ? null : $this->toRun($row);
    }

    public function lastRun(string $threadId): ?Run
    {
        // Les identifiants sont des UUID v7 : leur ordre est celui de leur création.
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::RUNS.' WHERE thread_id = ? ORDER BY id DESC LIMIT 1', [$threadId]);

        return false === $row ? null : $this->toRun($row);
    }

    public function runByKey(string $agent, string $key): ?Run
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::RUNS.' WHERE agent = ? AND unique_key = ?', [$agent, $key]);

        return false === $row ? null : $this->toRun($row);
    }

    public function claim(string $runId, string $token, \DateTimeImmutable $now, \DateTimeImmutable $until): ?Run
    {
        // Une seule requête décide : de deux programmes qui tentent ensemble, un seul la voit modifier une ligne.
        $claimed = $this->connection->executeStatement(
            'UPDATE '.self::RUNS.' SET status = :running, started_at = COALESCE(started_at, :now), recoveries = recoveries + CASE WHEN status = :running THEN 1 ELSE 0 END, lease_token = :token, lease_until = :until'
            .' WHERE id = :id AND (status = :pending OR (status = :running AND (lease_until IS NULL OR lease_until < :now)))',
            ['running' => RunStatus::Running->value, 'pending' => RunStatus::Pending->value, 'now' => $now, 'until' => $until, 'token' => $token, 'id' => $runId],
            ['now' => Types::DATETIME_IMMUTABLE, 'until' => Types::DATETIME_IMMUTABLE],
        );

        return 1 === $claimed ? $this->run($runId) : null;
    }

    public function claimWaiting(string $runId, string $token, \DateTimeImmutable $now, \DateTimeImmutable $until): ?Run
    {
        return $this->connection->transactional(function () use ($runId, $token, $now, $until): ?Run {
            // Une seule requête décide, comme pour une prise en charge ordinaire.
            $claimed = $this->connection->executeStatement(
                'UPDATE '.self::RUNS.' SET status = :running, lease_token = :token, lease_until = :until WHERE id = :id AND status = :waiting',
                ['running' => RunStatus::Running->value, 'waiting' => RunStatus::AwaitingApproval->value, 'until' => $until, 'token' => $token, 'id' => $runId],
                ['until' => Types::DATETIME_IMMUTABLE],
            );

            if (1 !== $claimed) {
                return null;
            }

            $waiting = $this->run($runId) ?? throw new \LogicException('Un travail pris en charge ne peut pas avoir disparu.');
            $waited = null === $waiting->endedAt ? 0 : max(0, $now->getTimestamp() - $waiting->endedAt->getTimestamp());

            $this->connection->update(
                self::RUNS,
                ['ended_at' => null, 'waits_until' => null, 'waited_seconds' => $waiting->waitedSeconds + $waited],
                ['id' => $runId],
            );

            return $this->run($runId);
        });
    }

    public function keep(Run $run, string $token, \DateTimeImmutable $until): void
    {
        $this->saveHeld($run, $token, $token, $until);
    }

    public function release(Run $run, string $token): void
    {
        $this->saveHeld($run, $token, null, null);
    }

    public function abandoned(\DateTimeImmutable $now, int $limit): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM '.self::RUNS.' WHERE status = :running AND (lease_until IS NULL OR lease_until < :now) ORDER BY id LIMIT '.max(1, $limit),
            ['running' => RunStatus::Running->value, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        return array_map(self::text(...), $ids);
    }

    public function overdue(\DateTimeImmutable $now, int $limit): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM '.self::RUNS.' WHERE status = :waiting AND waits_until < :now ORDER BY id LIMIT '.max(1, $limit),
            ['waiting' => RunStatus::AwaitingApproval->value, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        return array_map(self::text(...), $ids);
    }

    public function spending(string $agent, \DateTimeImmutable $since): array
    {
        $row = $this->connection->fetchNumeric(
            'SELECT COUNT(*), COALESCE(SUM(cost_micros), 0) FROM '.self::RUNS.' WHERE agent = :agent AND created_at >= :since',
            ['agent' => $agent, 'since' => $since],
            ['since' => Types::DATETIME_IMMUTABLE],
        );

        return [
            'runs' => is_numeric($row[0] ?? null) ? (int) $row[0] : 0,
            'costMicros' => is_numeric($row[1] ?? null) ? (int) $row[1] : 0,
        ];
    }

    public function append(string $threadId, string $runId, EntryKind $kind, array $payload, ?string $token = null): Entry
    {
        return $this->connection->transactional(function () use ($threadId, $runId, $kind, $payload, $token): Entry {
            if (null !== $token && $token !== $this->connection->fetchOne('SELECT lease_token FROM '.self::RUNS.' WHERE id = ?', [$runId])) {
                throw LeaseLost::of($runId);
            }

            $last = $this->connection->fetchOne('SELECT MAX(sequence) FROM '.self::ENTRIES.' WHERE thread_id = ?', [$threadId]);
            $entry = new Entry($threadId, $runId, (is_numeric($last) ? (int) $last : 0) + 1, $kind, $payload, $this->clock->now());

            // Deux programmes qui écriraient le même rang sont départagés par la clé primaire.
            $this->connection->insert(self::ENTRIES, [
                'thread_id' => $entry->threadId,
                'sequence' => $entry->sequence,
                'run_id' => $entry->runId,
                'kind' => $entry->kind->value,
                'payload' => $entry->payload,
                'created_at' => $entry->createdAt,
            ], ['payload' => Types::JSON, 'created_at' => Types::DATETIME_IMMUTABLE]);

            return $entry;
        });
    }

    public function entries(string $threadId, int $after = 0): array
    {
        $entries = [];
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM '.self::ENTRIES.' WHERE thread_id = ? AND sequence > ? ORDER BY sequence', [$threadId, $after]);

        foreach ($rows as $row) {
            $payload = $this->connection->convertToPHPValue($row['payload'], Types::JSON);

            $entries[] = new Entry(
                self::text($row['thread_id']),
                self::text($row['run_id']),
                is_numeric($row['sequence']) ? (int) $row['sequence'] : 0,
                EntryKind::from(self::text($row['kind'])),
                \is_array($payload) ? $payload : [],
                $this->date($row['created_at']) ?? throw new \LogicException('Une ligne du fil sans date ne peut pas exister.'),
            );
        }

        return $entries;
    }

    public function transactional(\Closure $work): mixed
    {
        return $this->connection->transactional($work);
    }

    /**
     * Ajoute les trois tables à un schéma qui ne les porte pas encore.
     */
    public function configureSchema(Schema $schema): Schema
    {
        if ($schema->hasTable(self::THREADS)) {
            return $schema;
        }

        return $schema->edit()
            ->addTable(Table::editor()
                ->setUnquotedName(self::THREADS)
                ->addColumn(self::column('id', Types::GUID))
                ->addColumn(self::column('agent', Types::STRING, length: 190))
                ->addColumn(self::column('subject', Types::STRING, nullable: true, length: 190))
                ->addColumn(self::column('owner', Types::STRING, nullable: true, length: 190))
                ->addColumn(self::column('created_at', Types::DATETIME_IMMUTABLE))
                ->addPrimaryKeyConstraint(self::primaryKey('id'))
                ->addIndex(Index::editor()->setUnquotedName('synapse_threads_subject')->setUnquotedColumnNames('subject')->create())
                ->addIndex(Index::editor()->setUnquotedName('synapse_threads_owner')->setUnquotedColumnNames('owner')->create())
                ->create())
            ->addTable(Table::editor()
                ->setUnquotedName(self::RUNS)
                ->addColumn(self::column('id', Types::GUID))
                ->addColumn(self::column('thread_id', Types::GUID))
                ->addColumn(self::column('agent', Types::STRING, length: 190))
                ->addColumn(self::column('actor', Types::STRING, length: 190))
                ->addColumn(self::column('actor_is_service', Types::BOOLEAN))
                ->addColumn(self::column('status', Types::STRING, length: 32))
                ->addColumn(self::column('steps', Types::INTEGER))
                ->addColumn(self::column('cost_micros', Types::BIGINT))
                ->addColumn(self::column('limit_reached', Types::STRING, nullable: true, length: 16))
                ->addColumn(self::column('error', Types::TEXT, nullable: true))
                ->addColumn(self::column('created_at', Types::DATETIME_IMMUTABLE))
                ->addColumn(self::column('started_at', Types::DATETIME_IMMUTABLE, nullable: true))
                ->addColumn(self::column('ended_at', Types::DATETIME_IMMUTABLE, nullable: true))
                ->addColumn(self::column('unique_key', Types::STRING, nullable: true, length: 190))
                ->addColumn(self::column('parent_id', Types::GUID, nullable: true))
                ->addColumn(self::column('recoveries', Types::INTEGER))
                ->addColumn(self::column('waits_until', Types::DATETIME_IMMUTABLE, nullable: true))
                ->addColumn(self::column('waited_seconds', Types::INTEGER))
                ->addColumn(self::column('lease_token', Types::STRING, nullable: true, length: 36))
                ->addColumn(self::column('lease_until', Types::DATETIME_IMMUTABLE, nullable: true))
                ->addPrimaryKeyConstraint(self::primaryKey('id'))
                ->addIndex(Index::editor()->setUnquotedName('synapse_runs_thread')->setUnquotedColumnNames('thread_id')->create())
                ->addIndex(Index::editor()->setUnquotedName('synapse_runs_parent')->setUnquotedColumnNames('parent_id')->create())
                ->addIndex(Index::editor()->setUnquotedName('synapse_runs_status')->setUnquotedColumnNames('status', 'lease_until')->create())
                ->addIndex(Index::editor()->setUnquotedName('synapse_runs_agent_day')->setUnquotedColumnNames('agent', 'created_at')->create())
                ->addIndex(Index::editor()->setUnquotedName('synapse_runs_key')->setUnquotedColumnNames('agent', 'unique_key')->setType(IndexType::UNIQUE)->create())
                ->create())
            ->addTable(Table::editor()
                ->setUnquotedName(self::ENTRIES)
                ->addColumn(self::column('thread_id', Types::GUID))
                ->addColumn(self::column('sequence', Types::INTEGER))
                ->addColumn(self::column('run_id', Types::GUID))
                ->addColumn(self::column('kind', Types::STRING, length: 32))
                ->addColumn(self::column('payload', Types::JSON))
                ->addColumn(self::column('created_at', Types::DATETIME_IMMUTABLE))
                ->addPrimaryKeyConstraint(self::primaryKey('thread_id', 'sequence'))
                ->addIndex(Index::editor()->setUnquotedName('synapse_entries_run')->setUnquotedColumnNames('run_id')->create())
                ->create())
            ->create();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toRun(array $row): Run
    {
        return new Run(
            self::text($row['id']),
            self::text($row['thread_id']),
            self::text($row['agent']),
            true === $this->connection->convertToPHPValue($row['actor_is_service'], Types::BOOLEAN)
                ? Actor::service(self::text($row['actor']))
                : Actor::person(self::text($row['actor'])),
            RunStatus::from(self::text($row['status'])),
            is_numeric($row['steps']) ? (int) $row['steps'] : 0,
            is_numeric($row['cost_micros']) ? (int) $row['cost_micros'] : 0,
            null === $row['limit_reached'] ? null : Limit::from(self::text($row['limit_reached'])),
            self::nullableText($row['error']),
            $this->date($row['created_at']) ?? throw new \LogicException('Un travail sans date de création ne peut pas exister.'),
            $this->date($row['started_at']),
            $this->date($row['ended_at']),
            self::nullableText($row['unique_key']),
            is_numeric($row['recoveries']) ? (int) $row['recoveries'] : 0,
            $this->date($row['waits_until']),
            is_numeric($row['waited_seconds']) ? (int) $row['waited_seconds'] : 0,
            self::nullableText($row['parent_id']),
        );
    }

    /**
     * Enregistre un travail que ce jeton tient, et pose le bail qui suit.
     */
    private function saveHeld(Run $run, string $token, ?string $nextToken, ?\DateTimeImmutable $until): void
    {
        $saved = $this->connection->update(
            self::RUNS,
            self::valuesOf($run) + ['lease_token' => $nextToken, 'lease_until' => $until],
            ['id' => $run->id, 'lease_token' => $token],
            self::RUN_TYPES + ['lease_until' => Types::DATETIME_IMMUTABLE],
        );

        if (1 !== $saved) {
            throw LeaseLost::of($run->id);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function valuesOf(Run $run): array
    {
        return [
            'thread_id' => $run->threadId,
            'agent' => $run->agent,
            'actor' => $run->actor->identifier,
            'actor_is_service' => $run->actor->isService,
            'status' => $run->status->value,
            'steps' => $run->steps,
            'cost_micros' => $run->costMicros,
            'limit_reached' => $run->limit?->value,
            'error' => $run->error,
            'created_at' => $run->createdAt,
            'started_at' => $run->startedAt,
            'ended_at' => $run->endedAt,
            'unique_key' => $run->key,
            'parent_id' => $run->parentId,
            'recoveries' => $run->recoveries,
            'waits_until' => $run->waitsUntil,
            'waited_seconds' => $run->waitedSeconds,
        ];
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        $date = $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

        return $date instanceof \DateTimeImmutable ? $date : null;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function nullableText(mixed $value): ?string
    {
        return null === $value ? null : self::text($value);
    }

    /**
     * @param non-empty-string $name
     * @param non-empty-string $type
     */
    private static function column(string $name, string $type, bool $nullable = false, ?int $length = null): Column
    {
        $column = Column::editor()->setUnquotedName($name)->setTypeName($type)->setNotNull(!$nullable);

        if (null !== $length) {
            $column->setLength($length);
        }

        return $column->create();
    }

    /**
     * @param non-empty-string $column
     * @param non-empty-string ...$others
     */
    private static function primaryKey(string $column, string ...$others): PrimaryKeyConstraint
    {
        $names = [new UnqualifiedName(Identifier::unquoted($column))];
        foreach ($others as $other) {
            $names[] = new UnqualifiedName(Identifier::unquoted($other));
        }

        return new PrimaryKeyConstraint(null, $names, true);
    }
}
