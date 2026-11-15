<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DbalThreadStore;
use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\Limit;
use ArnaudMoncondhuy\Synapse\Run;
use ArnaudMoncondhuy\Synapse\RunStatus;
use ArnaudMoncondhuy\Synapse\Thread;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Le magasin en base, éprouvé sur une vraie base, en mémoire.
 */
final class DbalThreadStoreTest extends TestCase
{
    private DbalThreadStore $store;

    protected function setUp(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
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

    public function testARunIsInsertedThenUpdated(): void
    {
        $now = new \DateTimeImmutable('2026-11-15 10:00:00');
        $run = Run::pending('018f0000-0000-7000-8000-000000000002', '018f0000-0000-7000-8000-000000000001', 'librarian', Actor::service('return-desk'), $now);
        $this->store->saveRun($run);
        self::assertEquals($run, $this->store->run($run->id));

        $stopped = $run->started($now)->afterModelCall(1500)->stoppedBy(Limit::Cost, $now->modify('+3 seconds'));
        $this->store->saveRun($stopped);

        self::assertEquals($stopped, $this->store->run($run->id));
        self::assertSame(RunStatus::LimitReached, $this->store->run($run->id)?->status);
    }

    public function testTheLastRunOfAThreadIsTheMostRecentOne(): void
    {
        $now = new \DateTimeImmutable('2026-11-15 10:00:00');
        $thread = '018f0000-0000-7000-8000-000000000001';
        $this->store->saveRun(Run::pending('018f0000-0000-7000-8000-000000000002', $thread, 'librarian', Actor::service('return-desk'), $now));
        $this->store->saveRun(Run::pending('018f0000-0000-7000-8000-000000000003', $thread, 'librarian', Actor::service('return-desk'), $now));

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
    }
}
