<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * Un journal dont la base ne répond plus à l'écriture.
 */
final class FailingCallLog implements CallLog
{
    public function record(CallRecord $record): void
    {
        throw new \RuntimeException('Base injoignable.');
    }

    public function spentSince(\DateTimeImmutable $since, Currency $reference, ?Purpose $purpose = null): Money
    {
        return Money::zero($reference);
    }

    public function spentInRun(string $run, Currency $reference): Money
    {
        return Money::zero($reference);
    }

    public function tally(\DateTimeImmutable $since): array
    {
        return [];
    }

    public function search(CallQuery $query, int $limit = 50, int $offset = 0): array
    {
        return [];
    }

    public function count(CallQuery $query): int
    {
        return 0;
    }

    public function get(string $id): ?CallRecord
    {
        return null;
    }

    public function breakdown(CallQuery $query, CallGrouping $by): array
    {
        return [];
    }
}
