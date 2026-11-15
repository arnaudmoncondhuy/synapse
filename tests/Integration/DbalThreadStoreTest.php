<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DbalThreadStore;
use ArnaudMoncondhuy\Synapse\Entry;
use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\LeaseLost;
use ArnaudMoncondhuy\Synapse\Limit;
use ArnaudMoncondhuy\Synapse\Run;
use ArnaudMoncondhuy\Synapse\RunAlreadyStarted;
use ArnaudMoncondhuy\Synapse\RunStatus;
use ArnaudMoncondhuy\Synapse\Thread;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Le magasin en base, éprouvé sur une vraie base, en mémoire.
 */
final class DbalThreadStoreTest extends TestCase
{
    private const string THREAD = '018f0000-0000-7000-8000-000000000001';
    private const string RUN = '018f0000-0000-7000-8000-000000000002';

    private DbalThreadStore $store;

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection = $connection;
        $this->store = new DbalThreadStore($connection);

        foreach ($this->store->configureSchema(new Schema())->toSql($connection->getDatabasePlatform()) as $statement) {
            $connection->executeStatement($statement);
        }
    }

    public function testAThreadComesBackAsItWasOpened(): void
    {
        $thread = new Thread('018f0000-0000-7000-8000-000000000001', 'librarian', 'book:12', 'member:7', new \DateTimeImmutable('2026-11-15 10:00:00'));
        $this->store->openThread($thread);

        self::assertEquals($thread, $this->store->thread($thread->id));
        self::assertNull($this->store->thread('018f0000-0000-7000-8000-00000000dead'));
    }

    public function testARunIsTakenUpByOneProgramAtATime(): void
    {
        $now = new \DateTimeImmutable('2026-11-15 10:00:00');
        $run = Run::pending(self::RUN, self::THREAD, 'librarian', Actor::service('return-desk'), $now, 'return:42');
        $this->store->createRun($run);
        self::assertEquals($run, $this->store->run($run->id));

        $claimed = $this->store->claim($run->id, 'first', $now, $now->modify('+300 seconds'));

        self::assertSame(RunStatus::Running, $claimed?->status);
        self::assertSame(0, $claimed->recoveries);
        self::assertEquals($now, $claimed->startedAt);
        self::assertNull($this->store->claim($run->id, 'second', $now->modify('+10 seconds'), $now->modify('+310 seconds')));
        self::assertSame([], $this->store->abandoned($now->modify('+10 seconds'), 10));

        // Le bail échu, le travail est à reprendre : un autre programme l'obtient.
        self::assertSame([$run->id], $this->store->abandoned($now->modify('+301 seconds'), 10));
        self::assertSame(1, $this->store->claim($run->id, 'second', $now->modify('+301 seconds'), $now->modify('+601 seconds'))?->recoveries);
    }

    public function testOnlyTheHolderOfTheLeaseWrites(): void
    {
        $now = new \DateTimeImmutable('2026-11-15 10:00:00');
        $this->store->createRun(Run::pending(self::RUN, self::THREAD, 'librarian', Actor::person('claire'), $now));
        $run = $this->store->claim(self::RUN, 'holder', $now, $now->modify('+300 seconds'));
        self::assertNotNull($run);

        $this->store->keep($run->afterModelCall(1500), 'holder', $now->modify('+400 seconds'));
        $this->store->append(self::THREAD, self::RUN, EntryKind::Note, [], 'holder');
        self::assertSame(1500, $this->store->run(self::RUN)?->costMicros);

        self::assertInstanceOf(LeaseLost::class, $this->failureOf(fn () => $this->store->keep($run, 'intruder', $now)));
        self::assertInstanceOf(LeaseLost::class, $this->failureOf(fn () => $this->store->append(self::THREAD, self::RUN, EntryKind::Note, [], 'intruder')));
        self::assertInstanceOf(LeaseLost::class, $this->failureOf(fn () => $this->store->release($run, 'intruder')));

        $stopped = $run->afterModelCall(1500)->stoppedBy(Limit::Cost, $now->modify('+3 seconds'));
        $this->store->release($stopped, 'holder');

        self::assertEquals($stopped, $this->store->run(self::RUN));
        self::assertNull($this->store->claim(self::RUN, 'late', $now->modify('+1 day'), $now->modify('+2 days')), 'Un travail fini ne se reprend pas.');
    }

    public function testARunWaitingForADecisionIsTakenUpOnlyToDecide(): void
    {
        $now = new \DateTimeImmutable('2026-11-15 10:00:00');
        $this->store->createRun(Run::pending(self::RUN, self::THREAD, 'librarian', Actor::person('claire'), $now));
        $run = $this->store->claim(self::RUN, 'holder', $now, $now->modify('+300 seconds'));
        self::assertNotNull($run);

        $waiting = $run->awaitingApproval($now->modify('+10 seconds'), $now->modify('+1 day'));
        $this->store->release($waiting, 'holder');

        self::assertEquals($waiting, $this->store->run(self::RUN));
        self::assertNull($this->store->claim(self::RUN, 'worker', $now->modify('+1 hour'), $now->modify('+2 hours')), 'Un travail qui attend une décision ne se mène pas.');
        self::assertSame([], $this->store->abandoned($now->modify('+1 hour'), 10));
        self::assertSame([], $this->store->overdue($now->modify('+1 hour'), 10));
        self::assertSame([self::RUN], $this->store->overdue($now->modify('+2 days'), 10));

        $decided = $this->store->claimWaiting(self::RUN, 'decision', $now->modify('+70 seconds'), $now->modify('+370 seconds'));

        self::assertSame(RunStatus::Running, $decided?->status);
        self::assertSame(60, $decided->waitedSeconds);
        self::assertNull($decided->endedAt);
        self::assertNull($decided->waitsUntil);
        self::assertSame(0, $decided->recoveries);
        self::assertNull($this->store->claimWaiting(self::RUN, 'other-decision', $now->modify('+71 seconds'), $now->modify('+371 seconds')), 'Une seule décision l\'obtient.');

        $this->store->release($decided->readyAgain(), 'decision');
        self::assertSame(RunStatus::Running, $this->store->claim(self::RUN, 'worker', $now->modify('+80 seconds'), $now->modify('+380 seconds'))?->status);
    }

    public function testAKeyStartsOneRunPerAgent(): void
    {
        $now = new \DateTimeImmutable('2026-11-15 10:00:00');
        $this->store->createRun(Run::pending(self::RUN, self::THREAD, 'librarian', Actor::service('return-desk'), $now, 'return:42'));

        self::assertSame(self::RUN, $this->store->runByKey('librarian', 'return:42')?->id);
        self::assertNull($this->store->runByKey('librarian', 'return:43'));
        self::assertInstanceOf(RunAlreadyStarted::class, $this->failureOf(fn () => $this->store->createRun(
            Run::pending('018f0000-0000-7000-8000-000000000009', self::THREAD, 'librarian', Actor::service('return-desk'), $now, 'return:42'),
        )));

        // La même clé chez un autre agent, et l'absence de clé, ne se gênent pas.
        $this->store->createRun(Run::pending('018f0000-0000-7000-8000-00000000000a', self::THREAD, 'desk', Actor::service('return-desk'), $now, 'return:42'));
        $this->store->createRun(Run::pending('018f0000-0000-7000-8000-00000000000b', self::THREAD, 'librarian', Actor::person('claire'), $now));
        $this->store->createRun(Run::pending('018f0000-0000-7000-8000-00000000000c', self::THREAD, 'librarian', Actor::person('claire'), $now));

        $handed = Run::pending('018f0000-0000-7000-8000-00000000000d', self::THREAD, 'desk', Actor::person('claire'), $now, 'delegated:1', self::RUN);
        $this->store->createRun($handed);
        self::assertSame(self::RUN, $this->store->run($handed->id)?->parentId);

        self::assertSame(['runs' => 3, 'costMicros' => 0], $this->store->spending('librarian', $now));
        self::assertSame(['runs' => 0, 'costMicros' => 0], $this->store->spending('librarian', $now->modify('+1 second')));
    }

    public function testWritesOfABlockAreAllKeptOrAllDropped(): void
    {
        $failure = $this->failureOf(function (): void {
            $this->store->transactional(function (): never {
                $this->store->openThread(new Thread(self::THREAD, 'librarian', null, null, new \DateTimeImmutable('2026-11-15 10:00:00')));

                throw new \DomainException('Tout s\'arrête.');
            });
        });

        self::assertInstanceOf(\DomainException::class, $failure);
        self::assertNull($this->store->thread(self::THREAD));
    }

    public function testTheLastRunOfAThreadIsTheMostRecentOne(): void
    {
        $now = new \DateTimeImmutable('2026-11-15 10:00:00');
        $thread = '018f0000-0000-7000-8000-000000000001';
        $this->store->createRun(Run::pending('018f0000-0000-7000-8000-000000000002', $thread, 'librarian', Actor::service('return-desk'), $now));
        $this->store->createRun(Run::pending('018f0000-0000-7000-8000-000000000003', $thread, 'librarian', Actor::service('return-desk'), $now));

        self::assertSame('018f0000-0000-7000-8000-000000000003', $this->store->lastRun($thread)?->id);
        self::assertNull($this->store->lastRun('018f0000-0000-7000-8000-00000000dead'));
    }

    public function testEntriesAreNumberedInTheOrderTheyAreWritten(): void
    {
        $thread = '018f0000-0000-7000-8000-000000000001';
        $run = '018f0000-0000-7000-8000-000000000002';

        $first = $this->store->append($thread, $run, EntryKind::UserMessage, ['message' => ['content' => 'Combien d\'exemplaires ?']]);
        $second = $this->store->append($thread, $run, EntryKind::Note, ['code' => 'limit_reached', 'limit' => 'steps']);
        $this->store->append('018f0000-0000-7000-8000-00000000beef', $run, EntryKind::Note, []);

        self::assertSame(1, $first->sequence);
        self::assertSame(2, $second->sequence);

        $entries = $this->store->entries($thread);
        self::assertCount(2, $entries);
        self::assertSame(EntryKind::UserMessage, $entries[0]->kind);
        self::assertSame(['message' => ['content' => 'Combien d\'exemplaires ?']], $entries[0]->payload);
        self::assertSame(['code' => 'limit_reached', 'limit' => 'steps'], $entries[1]->payload);

        // Une ligne porte l'heure de l'horloge qu'on donne au magasin.
        $dated = new DbalThreadStore($this->connection, new MockClock('2026-11-16 09:30:00'));
        self::assertEquals(new \DateTimeImmutable('2026-11-16 09:30:00'), $dated->append('018f0000-0000-7000-8000-00000000feed', $run, EntryKind::Note, [])->createdAt);

        // Seule la suite du fil se lit, quand on dit après quel rang.
        self::assertSame([2], array_map(static fn (Entry $entry): int => $entry->sequence, $this->store->entries($thread, 1)));
        self::assertSame([], $this->store->entries($thread, 2));
    }

    /**
     * @param \Closure(): mixed $work
     */
    private function failureOf(\Closure $work): ?\Throwable
    {
        try {
            $work();
        } catch (\Throwable $failure) {
            return $failure;
        }

        return null;
    }
}
