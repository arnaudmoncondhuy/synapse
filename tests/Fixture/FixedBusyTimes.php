<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\BusyTimes;

final class FixedBusyTimes implements BusyTimes
{
    public function between(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return [];
    }
}
