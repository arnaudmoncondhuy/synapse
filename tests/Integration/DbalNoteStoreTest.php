<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DbalNoteStore;
use ArnaudMoncondhuy\Synapse\Note;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Les carnets de notes en base, éprouvés sur une vraie base, en mémoire.
 */
final class DbalNoteStoreTest extends TestCase
{
    public function testANoteIsWrittenReplacedAndRemovedInItsNotebook(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $store = new DbalNoteStore($connection);

        foreach ($store->configureSchema(new Schema())->toSql($connection->getDatabasePlatform()) as $statement) {
            $connection->executeStatement($statement);
        }

        $now = new \DateTimeImmutable('2026-11-15 10:00:00');
        $store->write('desk/owner/claire', new Note('gouts', 'Claire aime les romans courts.', 'Moins de deux cents pages.', $now));
        $store->write('desk/owner/claire', new Note('absences', 'Claire est absente le lundi.', 'Tous les lundis.', $now));
        $store->write('desk/owner/bruno', new Note('gouts', 'Bruno lit de la poésie.', 'Surtout Rimbaud.', $now));

        self::assertSame(['absences', 'gouts'], array_map(static fn (Note $note): string => $note->name, $store->notes('desk/owner/claire')));
        self::assertEquals(new Note('gouts', 'Bruno lit de la poésie.', 'Surtout Rimbaud.', $now), $store->note('desk/owner/bruno', 'gouts'));
        self::assertNull($store->note('desk/owner/bruno', 'absences'));

        $later = $now->modify('+1 day');
        $store->write('desk/owner/claire', new Note('gouts', 'Claire aime les nouvelles.', 'Elle a changé d\'avis.', $later));
        $store->remove('desk/owner/claire', 'absences');

        self::assertEquals([new Note('gouts', 'Claire aime les nouvelles.', 'Elle a changé d\'avis.', $later)], $store->notes('desk/owner/claire'));
        self::assertSame($store->configureSchema(new Schema())->toSql($connection->getDatabasePlatform()), $store->configureSchema($store->configureSchema(new Schema()))->toSql($connection->getDatabasePlatform()));
    }
}
