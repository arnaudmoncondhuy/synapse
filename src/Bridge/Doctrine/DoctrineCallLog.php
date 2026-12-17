<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CallTally;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Purpose;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Le journal en base, dans la table que décrit la correspondance Doctrine du paquet.
 *
 * Il écrit par la connexion, sans passer par le gestionnaire d'entités : enregistrer un appel ne
 * doit pas emporter avec lui les changements que l'application a en cours et n'a pas encore
 * validés.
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
        ], [
            'started_at' => Types::DATETIME_IMMUTABLE,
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
}
