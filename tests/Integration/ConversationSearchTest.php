<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineConversations;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ConversationSearchScenario;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\NullsAsPostgres;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * La recherche des fils d'un compte sur toutes ses fiches, dans la base.
 */
final class ConversationSearchTest extends TestCase
{
    private ?SynapseTestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        new Filesystem()->remove(sys_get_temp_dir().'/synapse-test');
    }

    public function testTheThreadsOfAnAccountAreFoundInTheDatabaseAcrossAllItsSubjectsByEveryCriterion(): void
    {
        $this->kernel = new SynapseTestKernel();
        $this->kernel->boot();
        $manager = $this->kernel->getContainer()->get('doctrine.orm.entity_manager');
        \assert($manager instanceof EntityManagerInterface);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $kept = $this->kernel->getContainer()->get('test.conversations');
        \assert($kept instanceof Conversations);
        ConversationSearchScenario::fill($kept);

        ConversationSearchScenario::find($kept);

        $chat = $this->kernel->getContainer()->get('test.chat');
        \assert($chat instanceof Chat);
        self::assertSame([ConversationSearchScenario::MAIN], array_map(static fn ($conversation): string => $conversation->id, $chat->findConversations('compte-1', new ConversationQuery(withoutSubject: true, mainFirst: true, limit: 1))), 'la discussion cherche de même');
    }

    public function testTheMainThreadComesFirstWhereverTheDatabasePutsNullValues(): void
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([new NullsAsPostgres()]);

        self::searchedIn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration));
    }

    /**
     * Sur un vrai PostgreSQL, quand SYNAPSE_TEST_POSTGRES_URL en nomme un (une base jetable : le
     * test y crée et y efface ses tables).
     */
    public function testTheThreadsAreFoundTheSameWayInPostgres(): void
    {
        $url = getenv('SYNAPSE_TEST_POSTGRES_URL');

        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('SYNAPSE_TEST_POSTGRES_URL ne nomme aucune base PostgreSQL.');
        }

        $connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql'])->parse($url));

        foreach ([DoctrineConversations::ATTACHMENTS, DoctrineConversations::MESSAGES, DoctrineConversations::TABLE] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        }

        self::searchedIn($connection);
    }

    private static function searchedIn(Connection $connection): void
    {
        $configuration = ORMSetup::createConfiguration(true);
        $configuration->setMetadataDriverImpl(new SimplifiedXmlDriver([\dirname(__DIR__, 2).'/config/doctrine' => 'ArnaudMoncondhuy\\Synapse']));
        $configuration->enableNativeLazyObjects(true);
        $configuration->setUseSchemaEditorApi(true);
        $manager = new EntityManager($connection, $configuration);
        new SchemaTool($manager)->createSchema(array_map($manager->getClassMetadata(...), [Conversation::class, ConversationMessage::class, ConversationAttachment::class]));

        $kept = new DoctrineConversations($connection);
        ConversationSearchScenario::fill($kept);
        ConversationSearchScenario::find($kept);
    }
}
