<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Agent\QuestionQueue;
use ArnaudMoncondhuy\Synapse\Agent\Transcriber;
use ArnaudMoncondhuy\Synapse\Bridge\Poppler\PopplerFileText;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ApiController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatController;
use ArnaudMoncondhuy\Synapse\Bursts;
use ArnaudMoncondhuy\Synapse\Conversation\ChatFiles;
use ArnaudMoncondhuy\Synapse\Conversation\FileReading;
use ArnaudMoncondhuy\Synapse\FileText;
use ArnaudMoncondhuy\Synapse\McpAgents;
use ArnaudMoncondhuy\Synapse\QuestionClosing;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\AbleTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Les services que l'application appelle elle-même, branchés par le paquet sur ses tables.
 */
final class ApplicationServicesTest extends TestCase
{
    private ?SynapseTestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        new Filesystem()->remove(sys_get_temp_dir().'/synapse-test');
    }

    public function testAQuestionLeftToAPersonIsKeptInItsTableClosedOnceAndExpired(): void
    {
        $manager = $this->boot();
        $queue = $this->service('test.questions', QuestionQueue::class);

        $question = $queue->ask('anne', 'Où travailles-tu le mercredi ?', ['À l\'atelier', 'À la maison'], 'note:12', 'Pour placer les rappels.');

        self::assertSame(['À l\'atelier', 'À la maison'], $queue->shown('anne')[0]->choices, 'les réponses toutes faites se relisent');
        self::assertSame('note:12', $queue->shown('anne')[0]->subject);
        self::assertNotNull($queue->refusal('anne', 'As-tu une voiture ?'), 'une seule ouverte à la fois');
        self::assertSame('Cette question a déjà été posée.', $this->queueFor(2)->refusal('anne', 'Où travailles tu le mercredi'));
        self::assertTrue($queue->postpone('anne', $question->id, new \DateTimeImmutable('+1 day')));
        self::assertSame([], $queue->shown('anne'));
        self::assertTrue($queue->answer('anne', $question->id, 'À l\'atelier'));
        self::assertFalse($queue->answer('anne', $question->id, 'À la maison'), 'fermée une fois, par une écriture conditionnelle');
        self::assertFalse($queue->answer('anne', 'pas-un-uuid', 'Oui'), 'un identifiant qui n\'en est pas un ne désigne aucune question');

        $row = $manager->getConnection()->fetchAssociative('SELECT account, answer, closed_as FROM synapse_question');
        self::assertSame(['account' => 'anne', 'answer' => 'À l\'atelier', 'closed_as' => QuestionClosing::Answered->value], $row);

        $manager->getConnection()->executeStatement("UPDATE synapse_question SET closed_at = NULL, closed_as = NULL, asked_at = '2026-01-01 10:00:00'");
        self::assertSame(1, $queue->expireStale());
        self::assertSame(QuestionClosing::Expired->value, $manager->getConnection()->fetchOne('SELECT closed_as FROM synapse_question'));
    }

    public function testTheBurstTableLetsOnlyTheLastRequestOfABurstThrough(): void
    {
        $this->boot();
        $bursts = $this->service('test.bursts', Bursts::class);
        $now = new \DateTimeImmutable('2026-12-21 10:00:00');

        $first = $bursts->note('themes:anne', $now);
        $last = $bursts->note('themes:anne', $now->modify('+5 seconds'));

        self::assertSame('2026-12-21 10:00:00', $bursts->get('themes:anne')?->startedAt->format('Y-m-d H:i:s'), 'la rafale garde le moment de sa première demande');
        self::assertFalse($bursts->pass('themes:anne', $first, $now->modify('+35 seconds')));
        self::assertTrue($bursts->pass('themes:anne', $first, $now->modify('+20 minutes'), longest: 600), 'trop longue, elle laisse passer une demande en route');
        self::assertTrue($bursts->pass('themes:anne', $last, $now->modify('+20 minutes')));
        self::assertFalse($bursts->pass('themes:anne', $last, $now->modify('+20 minutes')), 'un seul passage par ticket');
        self::assertNull($bursts->get('themes:anne'));
    }

    public function testTheAddressesOfEachMcpAgentAreKeptInTheirTable(): void
    {
        $this->boot();
        $agents = $this->service('test.mcp_agents', McpAgents::class);
        $now = new \DateTimeImmutable('2026-12-21 10:00:00');

        $agents->see('tablette', '203.0.113.7', null, $now);
        $agents->see('tablette', '203.0.113.7', 'anne', $now->modify('+1 hour'));
        $agents->see('tablette', '198.51.100.20', 'anne', $now->modify('+2 hours'));
        $agents->see('connecteur', '192.0.2.1', 'paul', $now->modify('+3 hours'));

        $addresses = $agents->addresses('tablette', $now->modify('-1 day'));
        self::assertSame(['198.51.100.20', '203.0.113.7'], array_map(static fn ($seen): string => $seen->address, $addresses), 'de la plus récente à la plus ancienne');
        self::assertSame(['2026-12-21 10:00', '2026-12-21 11:00', 'anne'], [$addresses[1]->firstSeenAt->format('Y-m-d H:i'), $addresses[1]->lastSeenAt->format('Y-m-d H:i'), $addresses[1]->account]);
        self::assertSame(['connecteur', 'tablette'], array_map(static fn ($seen): string => $seen->agent, $agents->latest()), 'le dernier passage de chaque agent');
        self::assertSame(2, $agents->forget($now->modify('+150 minutes')));
    }

    public function testTheTextOfAFileIsReadByPdftotextUnlessTheApplicationNamesAnotherReader(): void
    {
        $this->boot(new SynapseTestKernel(['file_text' => ['pages' => 5]]));

        self::assertInstanceOf(PopplerFileText::class, $this->service('test.file_text', FileText::class));
        self::assertStringContainsString('-l 5 - -', $this->service('test.file_text', PopplerFileText::class)->command());
    }

    public function testAPdfJoinedToTheChatGoesToTheModelAsItIsByDefault(): void
    {
        $this->boot(new SynapseTestKernel(withChat: true));

        self::assertNull(self::readingOf($this->service(ChatController::class, ChatController::class)));
    }

    public function testAPdfJoinedToTheChatIsReadOnTheServerWhenTheApplicationAsks(): void
    {
        $this->boot(new SynapseTestKernel(['file_text' => ['chat' => true]], withChat: true));

        self::assertInstanceOf(FileReading::class, self::readingOf($this->service(ChatController::class, ChatController::class)));
        self::assertInstanceOf(FileReading::class, self::readingOf($this->service(ApiController::class, ApiController::class)), 'l\'API du téléphone aussi');
    }

    public function testThePurposeThatTranscribesMustListen(): void
    {
        $this->kernel = new SynapseTestKernel(['purposes' => AbleTestPurpose::class, 'transcription_purpose' => 'plain']);

        try {
            $this->kernel->boot();
            self::fail('L\'application ne doit pas démarrer.');
        } catch (InvalidConfigurationException $refusal) {
            self::assertStringContainsString('qu\'il écoute : « audio »', $refusal->getMessage());
        }

        $this->kernel = new SynapseTestKernel(['purposes' => AbleTestPurpose::class, 'transcription_purpose' => 'listen']);
        $this->kernel->boot();
        self::assertInstanceOf(Transcriber::class, $this->kernel->getContainer()->get(Transcriber::class));
    }

    private function queueFor(int $open): QuestionQueue
    {
        $queue = $this->service('test.questions', QuestionQueue::class);
        $property = new \ReflectionProperty(QuestionQueue::class, 'questions');
        $clock = new \ReflectionProperty(QuestionQueue::class, 'clock');

        return new QuestionQueue($property->getValue($queue), $clock->getValue($queue), null, $open);
    }

    private static function readingOf(object $controller): ?FileReading
    {
        $files = new \ReflectionProperty($controller, 'files')->getValue($controller);
        \assert($files instanceof ChatFiles);
        $reading = new \ReflectionProperty($files, 'reading')->getValue($files);

        return $reading instanceof FileReading ? $reading : null;
    }

    private function boot(?SynapseTestKernel $kernel = null): EntityManagerInterface
    {
        $this->kernel = $kernel ?? new SynapseTestKernel();
        $this->kernel->boot();

        $manager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());

        return $manager;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $id, string $class): object
    {
        \assert(null !== $this->kernel);
        $service = $this->kernel->getContainer()->get($id);
        \assert($service instanceof $class);

        return $service;
    }
}
