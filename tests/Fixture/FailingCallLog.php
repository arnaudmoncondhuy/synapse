<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\CallLog;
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
}
