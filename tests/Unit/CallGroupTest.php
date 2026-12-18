<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\CallGroup;
use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Role;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class CallGroupTest extends TestCase
{
    public function testAPurposeWrittenWithADotIsCountedUnderItsPartOfTheApplication(): void
    {
        $groups = CallGroup::fold([$this->call('learning.atelier', 300), $this->call('learning.reponse', 100), $this->call('chat', 50)], CallGrouping::Module);

        self::assertSame(['learning', 'chat'], array_map(static fn (CallGroup $group): string => $group->key, $groups), 'la partie qui dépense le plus passe en tête');
        self::assertSame([2, 1], array_map(static fn (CallGroup $group): int => $group->calls, $groups));
        self::assertSame(400, $groups[0]->spent->micros);
    }

    private function call(string $purpose, int $micros): CallRecord
    {
        return new CallRecord(Uuid::v7()->toRfc4122(), $purpose, Role::Light, 'm', null, new \DateTimeImmutable(), 10, Outcome::Answered, 1, 0, 0, 1, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, null, null, null, null);
    }
}
