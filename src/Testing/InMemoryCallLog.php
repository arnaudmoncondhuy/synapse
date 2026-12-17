<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CallTally;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * Un journal en mémoire, pour les tests d'une application : il garde chaque ligne, dans l'ordre.
 */
final class InMemoryCallLog implements CallLog
{
    /** @var list<CallRecord> */
    private array $records = [];

    public function record(CallRecord $record): void
    {
        $this->records[] = $record;
    }

    public function spentSince(\DateTimeImmutable $since, Currency $reference, ?Purpose $purpose = null): Money
    {
        $micros = 0;

        foreach ($this->records as $record) {
            if ($record->startedAt >= $since
                && $record->referenceCurrency === $reference
                && (null === $purpose || $record->purpose === (string) $purpose->value)) {
                $micros += $record->referenceCostMicros;
            }
        }

        return new Money($micros, $reference);
    }

    public function spentInRun(string $run, Currency $reference): Money
    {
        $micros = 0;

        foreach ($this->records as $record) {
            if ($record->run === $run && $record->referenceCurrency === $reference) {
                $micros += $record->referenceCostMicros;
            }
        }

        return new Money($micros, $reference);
    }

    /**
     * @return list<CallRecord>
     */
    public function records(): array
    {
        return $this->records;
    }

    public function last(): ?CallRecord
    {
        $last = array_key_last($this->records);

        return null === $last ? null : $this->records[$last];
    }

    public function tally(\DateTimeImmutable $since): array
    {
        return CallTally::fold(array_map(static fn (CallRecord $record): array => [
            'started_at' => $record->startedAt,
            'purpose' => $record->purpose,
            'model' => $record->model,
            'region' => $record->region,
            'outcome' => $record->outcome,
            'error' => $record->error,
            'reference_cost_micros' => $record->referenceCostMicros,
            'reference_currency' => $record->referenceCurrency,
            'duration_ms' => $record->durationMs,
        ], array_values(array_filter($this->records, static fn (CallRecord $record): bool => $record->startedAt >= $since))));
    }
}
