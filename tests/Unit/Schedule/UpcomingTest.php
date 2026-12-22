<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Schedule;

use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\KeptWord;
use ArnaudMoncondhuy\Synapse\Planned;
use ArnaudMoncondhuy\Synapse\Schedule\PlannedTasks;
use ArnaudMoncondhuy\Synapse\Schedule\PlannedWords;
use ArnaudMoncondhuy\Synapse\Schedule\Upcoming;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFeatureChoices;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryKeptWords;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryScheduledTasks;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\PlannedReminders;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Ce qui est prévu pour une personne : une seule liste, de ce que le paquet passera et de ce que
 * l'application annonce, où chacun ne voit et n'arrête que ce qui est à lui.
 */
final class UpcomingTest extends TestCase
{
    private MockClock $clock;

    private InMemoryScheduledTasks $tasks;

    private InMemoryKeptWords $words;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-22 09:00:00', 'UTC');
        $this->tasks = new InMemoryScheduledTasks();
        $this->words = new InMemoryKeptWords();
    }

    public function testOneListTellsWhatWillHappenAloneByItsNextHourWithItsFrequencyAndWhetherItStops(): void
    {
        $this->tasks->add($this->task('t1', 'anne', 'Le colis', 'P1D', '2026-12-23 08:00'));
        $this->tasks->add($this->task('t2', 'anne', 'Une fois', null, '2026-12-22 18:00'));
        $this->words->keep($this->word('w1', 'anne', "Penser  au\npain", '2026-12-22 17:00', null));
        $this->words->keep($this->word('w2', 'anne', 'Prendre le parapluie', null, 'maison'));

        $lines = array_map(static fn (Planned $one): array => [$one->source, $one->title, $one->at?->format('d H:i'), $one->frequency, $one->leaving, $one->stoppable], $this->upcoming()->of('anne'));

        self::assertSame([
            ['reminder', 'Le dentiste', '22 10:00', null, null, false],
            ['kept_word', 'Penser au pain', '22 17:00', null, null, true],
            ['task', 'Une fois', '22 18:00', null, null, true],
            ['task', 'Le colis', '23 08:00', 'chaque jour', null, true],
            ['reminder', 'La veille du colis', null, 'tous les 3 jours', null, false],
            ['kept_word', 'Prendre le parapluie', null, null, 'maison', true],
        ], $lines);
    }

    public function testWhatWillNotHappenAnyMoreIsNotPlanned(): void
    {
        $this->tasks->add($this->task('t1', 'paul', 'Le colis', 'P1D', '2026-12-23 08:00'));
        $this->tasks->stop('t1', 'paul', $this->clock->now(), 'paul');
        $this->words->keep($this->word('w1', 'paul', 'Hier', '2026-12-21 17:00', null, '2026-12-21 23:59'));
        $this->words->keep($this->word('w2', 'paul', 'Tombé', '2026-12-22 17:00', null));
        $this->words->fall('w2', $this->clock->now(), 'fait');

        self::assertSame([], $this->upcoming()->of('paul'));
    }

    public function testAPersonWhoSwitchedTheWakesOffHasNoKeptWordPlanned(): void
    {
        $this->words->keep($this->word('w1', 'paul', 'Penser au pain', '2026-12-22 17:00', null));

        self::assertCount(1, $this->upcoming()->of('paul'));
        self::assertSame([], $this->upcoming(['wakes' => 'off'])->of('paul'), 'il tomberait au lieu de sonner');
    }

    public function testAPersonSeesAndStopsOnlyWhatIsTheirs(): void
    {
        $this->tasks->add($this->task('t1', 'paul', 'Le colis', null, '2026-12-23 08:00'));
        $this->words->keep($this->word('w1', 'paul', 'Penser au pain', '2026-12-22 17:00', null));
        $upcoming = $this->upcoming();

        self::assertSame([], $upcoming->of('zoe'));
        self::assertFalse($upcoming->stop('zoe', 'task', 't1'));
        self::assertFalse($upcoming->stop('zoe', 'kept_word', 'w1'));
        self::assertCount(2, $upcoming->of('paul'));

        self::assertTrue($upcoming->stop('paul', 'task', 't1'));
        self::assertTrue($upcoming->stop('paul', 'kept_word', 'w1'));
        self::assertFalse($upcoming->stop('paul', 'kept_word', 'w1'), 'une seule fois');
        self::assertFalse($upcoming->stop('paul', 'inconnue', 'x'));
        self::assertSame([], $upcoming->of('paul'));
    }

    public function testALineWithoutAnHourAFrequencyOrADepartureIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Planned('reminder', 'x', 'Un jour');
    }

    /**
     * @param array<string, string> $features
     */
    private function upcoming(array $features = []): Upcoming
    {
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize(['roles' => [], 'models' => [], 'features' => $features])));

        return new Upcoming([new PlannedTasks($this->tasks), new PlannedWords($this->words, new Features($store, new InMemoryFeatureChoices())), new PlannedReminders()], $this->clock);
    }

    private function task(string $id, string $account, string $title, ?string $every, string $next): ScheduledTask
    {
        return new ScheduledTask($id, $account, null, null, 'chat', $title, 'Regarder.', $every, new \DateTimeImmutable($next, new \DateTimeZone('UTC')), ScheduledTaskState::Active, $this->clock->now());
    }

    private function word(string $id, string $account, string $text, ?string $ringAt, ?string $leaving, string $until = '2026-12-22 23:59'): KeptWord
    {
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable($time, new \DateTimeZone('UTC'));

        return new KeptWord($id, 'day', $account, 'i1', $text, $this->clock->now(), null === $ringAt ? null : $at($ringAt), $leaving, null, $at($until));
    }
}
