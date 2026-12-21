<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ConversationSearchScenario;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\ORM\EntityManagerInterface;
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
}
