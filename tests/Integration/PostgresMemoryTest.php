<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineFacts;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\PostgresMemoryChunks;
use ArnaudMoncondhuy\Synapse\ChunkQuery;
use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\EvidenceKinds;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactCertainty;
use ArnaudMoncondhuy\Synapse\FactOrigin;
use ArnaudMoncondhuy\Synapse\FactStatus;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryHit;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\MemoryWords;
use ArnaudMoncondhuy\Synapse\Reliability;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

/**
 * La mémoire sur un vrai PostgreSQL avec pgvector, quand SYNAPSE_TEST_POSTGRES_URL en nomme un
 * (une base jetable : le test y crée et y efface ses tables) ; ignoré sinon.
 *
 * Il vérifie la table des faits telle que Doctrine la crée, la reprise d'une table de faits d'une
 * application sous les mêmes identifiants, et les morceaux rangés dans une table d'application
 * déjà en place (identifiants UUID, configuration de recherche sans accents, empreintes de 3072).
 */
final class PostgresMemoryTest extends TestCase
{
    private const string ACCOUNT = '0193f1a0-0000-7000-8000-00000000a001';

    private Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('SYNAPSE_TEST_POSTGRES_URL');

        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('SYNAPSE_TEST_POSTGRES_URL ne nomme aucune base PostgreSQL.');
        }

        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql'])->parse($url));

        foreach (['synapse_fact', 'fact', 'memory_chunk', PostgresMemoryChunks::TABLE] as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
    }

    public function testTheFactsTableDoctrineCreatesKeepsAndReadsFacts(): void
    {
        foreach ($this->factsSchema() as $sql) {
            $this->connection->executeStatement($sql);
        }

        $facts = new DoctrineFacts($this->connection, self::kinds());
        $at = new \DateTimeImmutable('2026-12-21 08:30:00');
        $fact = Fact::retained('0193F1A0-0000-7000-8000-00000000F001', MemoryScope::Person, self::ACCOUNT, null, self::ACCOUNT, 'Élève des poules.', 'Vu dans une note.', FactCertainty::Probable, [new Evidence('note', 'Les poules ont pondu.', 'n-1', Reliability::Life)], FactOrigin::Assistant, $at, 'maison');
        $facts->save($fact);
        $facts->save($fact->confirmed($at->modify('+1 hour')));

        $read = $facts->get('0193f1a0-0000-7000-8000-00000000f001');
        self::assertNotNull($read);
        self::assertSame(FactStatus::Confirmed, $read->status);
        self::assertSame('maison', $read->topic);
        self::assertSame('2026-12-21 09:30', $read->updatedAt->format('Y-m-d H:i'));
        self::assertSame('n-1', $read->evidence[0]->source);
        self::assertSame($read->id, $facts->saying('ÉLÈVE DES POULES.', self::ACCOUNT)?->id, 'la casse des lettres accentuées ne dépend pas de la base');

        $facts->save($read->closed('Plus de poules.', $at->modify('+2 hours')));
        self::assertSame([], $facts->ofAccount(self::ACCOUNT));
        self::assertCount(1, $facts->ofAccount(self::ACCOUNT, closedToo: true));
        self::assertSame([], $facts->recall(self::ACCOUNT, null, 10));
    }

    public function testAnApplicationsFactsAreTakenUnderTheSameIdsClosedAndRejectedOnesIncluded(): void
    {
        foreach ($this->factsSchema() as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->connection->executeStatement(<<<'SQL'
            CREATE TABLE fact (id UUID NOT NULL, statement VARCHAR(255) NOT NULL, reasoning TEXT NOT NULL, certainty VARCHAR(16) NOT NULL,
                evidence JSON NOT NULL, origin VARCHAR(8) NOT NULL, status VARCHAR(16) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, replaces JSON DEFAULT '[]' NOT NULL, topic VARCHAR(16) DEFAULT NULL,
                by_connector BOOLEAN DEFAULT false NOT NULL, closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, replaced_by UUID DEFAULT NULL,
                closed_why VARCHAR(500) DEFAULT NULL, account_id UUID NOT NULL, PRIMARY KEY (id))
            SQL);
        $rows = [
            ['0193f1a0-0000-7000-8000-00000000b001', 'Fait réviser sa voiture chez Dupont.', 'sure', '[{"kind":"said","text":"Ma voiture va chez Dupont.","note":null},{"kind":"mail","text":"Votre révision est prévue.","note":null,"mail":"0193f1a0-0000-7000-8000-00000000c001"}]', 'human', 'confirmed', null, null, null, 'false'],
            ['0193f1a0-0000-7000-8000-00000000b002', 'Habite rue des Lilas.', 'probable', '[{"kind":"note","text":"Livraison rue des Lilas.","note":"0193f1a0-0000-7000-8000-00000000d001","proved":"Habite Lilas."},{"kind":"web","text":"Plan du quartier.","note":null,"url":"https://plan.example/lilas"}]', 'ai', 'active', '2026-12-15 10:00:00', 'A déménagé.', '0193f1a0-0000-7000-8000-00000000b001', 'true'],
            ['0193f1a0-0000-7000-8000-00000000b003', 'Aime le garage rock.', 'hypothesis', '[{"kind":"habit","text":"Écoute du rock le soir.","note":null}]', 'ai', 'rejected', null, null, null, 'false'],
        ];

        foreach ($rows as [$id, $statement, $certainty, $evidence, $origin, $status, $closedAt, $closedWhy, $replacedBy, $byConnector]) {
            $this->connection->executeStatement(
                "INSERT INTO fact (id, statement, reasoning, certainty, evidence, origin, status, created_at, updated_at, replaces, topic, by_connector, closed_at, replaced_by, closed_why, account_id)
                 VALUES (?, ?, 'Vu.', ?, ?, ?, ?, '2026-12-01 09:00:00', '2026-12-02 09:00:00', '[]', 'maison', ?, ?, ?, ?, ?)",
                [$id, $statement, $certainty, $evidence, $origin, $status, $byConnector, $closedAt, $replacedBy, $closedWhy, self::ACCOUNT],
            );
        }

        $this->connection->executeStatement(self::takeOver());

        $facts = new DoctrineFacts($this->connection, self::kinds());
        $kept = $facts->get('0193f1a0-0000-7000-8000-00000000b001');
        $closed = $facts->get('0193f1a0-0000-7000-8000-00000000b002');
        $rejected = $facts->get('0193f1a0-0000-7000-8000-00000000b003');

        self::assertNotNull($kept);
        self::assertSame(FactCertainty::Sure, $kept->certainty);
        self::assertSame(Reliability::Person, $kept->reliability());
        self::assertSame(['said', 'mail'], array_map(static fn (Evidence $proof): string => $proof->kind, $kept->evidence));
        self::assertSame('0193f1a0-0000-7000-8000-00000000c001', $kept->evidence[1]->source);
        self::assertSame('2026-12-01 09:00', $kept->createdAt->format('Y-m-d H:i'));

        self::assertNotNull($closed);
        self::assertTrue($closed->isClosed());
        self::assertSame('A déménagé.', $closed->closedWhy);
        self::assertSame('0193f1a0-0000-7000-8000-00000000b001', $closed->replacedBy);
        self::assertSame('connector', $closed->heldBy);
        self::assertSame('Habite Lilas.', $closed->evidence[0]->proved);
        self::assertSame('https://plan.example/lilas', $closed->evidence[1]->source);
        self::assertTrue($closed->restsOn('note', '0193f1a0-0000-7000-8000-00000000d001'));

        self::assertNotNull($rejected);
        self::assertSame(FactStatus::Rejected, $rejected->status);
        self::assertSame($rejected->id, $facts->saying('aime le GARAGE rock.', self::ACCOUNT)?->id, 'un fait écarté se retrouve, pour ne pas revenir');

        $this->connection->executeStatement(self::takeOver());
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM synapse_fact'), 'la reprise relancée ne refait rien');
    }

    public function testTheChunksOfAnApplicationsOwnTableAreSearchedByWordsWithoutAccentsAndBySense(): void
    {
        foreach ([...PostgresMemoryChunks::unaccented('synapse_test_fr'), ...PostgresMemoryChunks::schema('memory_chunk', 'synapse_test_fr', 3072, 'UUID')] as $sql) {
            $this->connection->executeStatement($sql);
        }

        $chunks = new PostgresMemoryChunks($this->connection, 'memory_chunk', 'synapse_test_fr');
        $garage = '0193f1a0-0000-7000-8000-00000000e001';
        $recipe = '0193f1a0-0000-7000-8000-00000000e002';
        $chunks->keep(self::ACCOUNT, new MemoryChunk('note', $garage, 0, new \DateTimeImmutable('2026-12-10 09:00:00+01:00'), 'Échéance du garage', 'Vidange de la voiture jeudi.'));
        $chunks->keep(self::ACCOUNT, new MemoryChunk('note', $recipe, 0, new \DateTimeImmutable('2026-12-11 09:00:00+01:00'), 'Recette', 'Le gâteau de mamie.'));
        $chunks->keep(self::ACCOUNT, new MemoryChunk('note', $recipe, 0, new \DateTimeImmutable('2026-12-11 09:00:00+01:00'), 'Recette', 'Le gâteau de mamie, 200 g de beurre.'));

        self::assertSame(['chunks' => 2, 'sensed' => 0, 'awaiting' => 2], $chunks->counts(self::ACCOUNT));
        self::assertSame(md5('2026-12-10T09:00:00+01:00'."\nÉchéance du garage\nVidange de la voiture jeudi.\n1"), $chunks->digests(self::ACCOUNT)['note|'.$garage.'|0']);

        foreach ($chunks->awaitingSense(self::ACCOUNT, 10) as $row) {
            $chunks->sense($row['id'], self::vector(str_contains($row['text'], 'Vidange') ? 0 : 1, 3072), 'gemini-embedding-2');
        }

        self::assertSame(['chunks' => 2, 'sensed' => 2, 'awaiting' => 0], $chunks->counts(self::ACCOUNT));

        $byWords = $chunks->search(self::ACCOUNT, new ChunkQuery(MemoryWords::of('ECHEANCES voitures')));
        self::assertSame([$garage], self::ids($byWords), 'sans accents, au pluriel comme au singulier');
        self::assertTrue($byWords[0]->byWords);

        $bySense = $chunks->search(self::ACCOUNT, new ChunkQuery([], self::vector(1, 768), 768));
        self::assertSame($recipe, $bySense[0]->sourceId, 'le début des empreintes se compare');
        self::assertNotNull($bySense[0]->near);

        self::assertSame([$garage], self::ids($chunks->search(self::ACCOUNT, new ChunkQuery(MemoryWords::of('gar'), typed: true))), 'pendant la frappe, le dernier mot est un début');
        self::assertSame([], $chunks->search('0193f1a0-0000-7000-8000-00000000a002', new ChunkQuery(MemoryWords::of('vidange'))), 'un compte ne trouve rien d\'un autre');
        self::assertSame([], $chunks->search(self::ACCOUNT, new ChunkQuery(MemoryWords::of('vidange'), sources: ['mail'])));
        self::assertSame([], $chunks->search(self::ACCOUNT, new ChunkQuery(MemoryWords::of('vidange'), since: new \DateTimeImmutable('2026-12-11 00:00:00+01:00'))));

        self::assertSame(1, $chunks->forget(self::ACCOUNT, ['note|'.$garage.'|0']));
        self::assertSame(1, $chunks->counts(self::ACCOUNT)['chunks']);
    }

    public function testThePackagesOwnChunksTableTakesAnyAccount(): void
    {
        foreach (PostgresMemoryChunks::schema() as $sql) {
            $this->connection->executeStatement($sql);
        }

        $chunks = new PostgresMemoryChunks($this->connection);
        $chunks->keep('anne@exemple.fr', new MemoryChunk(MemoryChunk::FACT, 'f-1', 0, new \DateTimeImmutable('2026-12-10 09:00:00'), 'Ce que l\'assistant sait', 'Élève des poules.'));

        self::assertSame(['f-1'], self::ids($chunks->search('anne@exemple.fr', new ChunkQuery(MemoryWords::of('poules')))));
    }

    /**
     * @return list<string>
     */
    private function factsSchema(): array
    {
        $configuration = ORMSetup::createConfiguration(true);
        $configuration->setMetadataDriverImpl(new SimplifiedXmlDriver([\dirname(__DIR__, 2).'/config/doctrine' => 'ArnaudMoncondhuy\\Synapse']));
        $configuration->enableNativeLazyObjects(true);
        $manager = new EntityManager($this->connection, $configuration);

        return new SchemaTool($manager)->getCreateSchemaSql([$manager->getClassMetadata(Fact::class)]);
    }

    /**
     * La reprise de la table de faits de l'application, telle que sa migration l'écrit.
     */
    private static function takeOver(): string
    {
        return <<<'SQL'
            INSERT INTO synapse_fact (id, scope, account, subject, author, statement, reasoning, certainty, evidence, origin, status,
                created_at, updated_at, topic, closed_at, closed_why, replaced_by, replaces, held_by)
            SELECT f.id, 'person', f.account_id::text, NULL, f.account_id::text, f.statement, f.reasoning, f.certainty,
                COALESCE((SELECT json_agg(json_strip_nulls(json_build_object('kind', e->>'kind', 'text', e->>'text',
                    'source', COALESCE(e->>'url', e->>'mail', e->>'note'), 'proved', e->>'proved')))
                    FROM json_array_elements(f.evidence) e), '[]'::json),
                f.origin, f.status, f.created_at, f.updated_at, f.topic, f.closed_at, f.closed_why, f.replaced_by, f.replaces,
                CASE WHEN f.by_connector THEN 'connector' END
            FROM fact f
            ON CONFLICT (id) DO NOTHING
            SQL;
    }

    private static function kinds(): EvidenceKinds
    {
        return EvidenceKinds::declared([
            'note' => ['rank' => 'life', 'source' => true],
            'habit' => ['rank' => 'life'],
            'place' => ['rank' => 'life'],
            'answer' => ['rank' => 'person'],
            'mail' => ['rank' => 'others', 'source' => true],
            'document' => ['rank' => 'others', 'source' => true],
        ]);
    }

    /**
     * @return list<float>
     */
    private static function vector(int $theme, int $dimensions): array
    {
        return array_map(static fn (int $index): float => match ($index) {
            $theme => 1.0,
            $dimensions - 1 => 0.01,
            default => 0.0,
        }, range(0, $dimensions - 1));
    }

    /**
     * @param list<MemoryHit> $hits
     *
     * @return list<string>
     */
    private static function ids(array $hits): array
    {
        return array_map(static fn (MemoryHit $hit): string => $hit->sourceId, $hits);
    }
}
