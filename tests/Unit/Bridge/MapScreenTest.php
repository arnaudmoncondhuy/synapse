<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Report\DailyReport;
use ArnaudMoncondhuy\Synapse\Bridge\Web\MapScreen;
use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\PurposeNames;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Schedule\TaskBook;
use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Ce que la carte relit du journal, qui continue de s'écrire pendant ce temps.
 */
final class MapScreenTest extends TestCase
{
    /**
     * @param int $second combien d'appels portent la même seconde
     */
    #[TestWith([1])]
    #[TestWith([7])]
    #[TestWith([1200])]
    public function testACallWrittenWhileTheMapReadsTheLogMakesItNeitherReadTwiceNorSkipAnother(int $second): void
    {
        $clock = new MockClock('2026-12-26 12:00:00');
        $inner = new InMemoryCallLog();

        for ($index = 0; $index < 1200; ++$index) {
            $inner->record(self::call(\sprintf('ancien-%04d', $index), $clock->now()->modify(\sprintf('-%d seconds', 10 + intdiv($index, $second))), ($index + 1) * 10_000));
        }

        $log = $this->writtenWhileRead($inner, static fn (int $read): CallRecord => self::call('nouveau-'.$read, $clock->now(), 0));
        $map = new MapScreen(new TaskBook([], [], [], TestPurpose::class), $log, $clock, new Timing(new \DateTimeZone('UTC')), new PurposeNames());

        $own = $map->view('24h')['own'] ?? null;
        self::assertSame(DailyReport::money([new Money(1200 * 1201 / 2 * 10_000, Currency::Usd)]), $own['spent'] ?? null, 'chaque appel a son prix : aucun ne remplace un autre');
    }

    private static function call(string $id, \DateTimeImmutable $at, int $micros): CallRecord
    {
        return new CallRecord($id, MapScreen::OWN.'doctor', Role::Light, 'm', 'global', $at, 1, Outcome::Answered, 1, 0, 0, 1, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, null, null, null, null);
    }

    /**
     * Un journal où un appel s'inscrit après chaque lecture.
     *
     * @param \Closure(int): CallRecord $new
     */
    private function writtenWhileRead(CallLog $log, \Closure $new): CallLog
    {
        return new class($log, $new) implements CallLog {
            private int $reads = 0;

            /** @param \Closure(int): CallRecord $new */
            public function __construct(private readonly CallLog $log, private readonly \Closure $new)
            {
            }

            public function record(CallRecord $record): void
            {
                $this->log->record($record);
            }

            public function search(CallQuery $query, int $limit = 50, int $offset = 0): array
            {
                $found = $this->log->search($query, $limit, $offset);
                $this->log->record(($this->new)(++$this->reads));

                return $found;
            }

            public function spentSince(\DateTimeImmutable $since, Currency $reference, ?Purpose $purpose = null): Money
            {
                return $this->log->spentSince($since, $reference, $purpose);
            }

            public function spentInRun(string $run, Currency $reference): Money
            {
                return $this->log->spentInRun($run, $reference);
            }

            public function tally(\DateTimeImmutable $since): array
            {
                return $this->log->tally($since);
            }

            public function count(CallQuery $query): int
            {
                return $this->log->count($query);
            }

            public function breakdown(CallQuery $query, CallGrouping $by): array
            {
                return $this->log->breakdown($query, $by);
            }

            public function get(string $id): ?CallRecord
            {
                return $this->log->get($id);
            }
        };
    }
}
