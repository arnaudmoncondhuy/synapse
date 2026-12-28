<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\AddedServerState;
use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\CodeSandbox;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\GestureReason;
use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\Agent\ToolConsents;
use ArnaudMoncondhuy\Synapse\Agent\WebResearch;
use ArnaudMoncondhuy\Synapse\Bridge\Console\BenchCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineConversations;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\PostgresMemoryChunks;
use ArnaudMoncondhuy\Synapse\Bridge\Google\KeyedVertexPlatforms;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\RemoteMcpToolbox;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\RemoteServer;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\RemoteTools;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ServerConnections;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ServerInstructions;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ToolboxMcpLoader;
use ArnaudMoncondhuy\Synapse\Bridge\Ovh\KeyedOvhPlatform;
use ArnaudMoncondhuy\Synapse\Bridge\Ovh\OvhPlatform;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallGroup;
use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CallTally;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\ChoosableTool;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversation\HeldAnswers;
use ArnaudMoncondhuy\Synapse\Conversation\MessageCodec;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\MissingSettings;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\EvidenceKinds;
use ArnaudMoncondhuy\Synapse\FactMemories;
use ArnaudMoncondhuy\Synapse\FactOrigin;
use ArnaudMoncondhuy\Synapse\Facts;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\Initiatives;
use ArnaudMoncondhuy\Synapse\KeptWord;
use ArnaudMoncondhuy\Synapse\KeptWords;
use ArnaudMoncondhuy\Synapse\Memory;
use ArnaudMoncondhuy\Synapse\Memory\FactRevision;
use ArnaudMoncondhuy\Synapse\Memory\GatewayMemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\Memory\MemoryIndex;
use ArnaudMoncondhuy\Synapse\Memory\MemorySearch;
use ArnaudMoncondhuy\Synapse\Memory\RevisionBounds;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryChunks;
use ArnaudMoncondhuy\Synapse\MemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\MemoryOrigin;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\MessageQuery;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\MissingReports;
use ArnaudMoncondhuy\Synapse\ModelRests;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Planned;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use ArnaudMoncondhuy\Synapse\Reliability;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Schedule\Upcoming;
use ArnaudMoncondhuy\Synapse\Schedule\WorkStep;
use ArnaudMoncondhuy\Synapse\SecretSeal;
use ArnaudMoncondhuy\Synapse\SettingsRejected;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\SynapseBundle;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMemoryChunks;
use ArnaudMoncondhuy\Synapse\Testing\ScriptedMemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ApplicationToolFactory;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\DrawingPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\EmbeddingPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FakeServiceClient;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FixedPrivateNames;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\HeardEvents;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\IntPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\LabelledTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\MessageSearchScenario;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\OwnMcpToolbox;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\PlainSeal;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\PlannedReminders;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\StoredKeys;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\AssignRepairTool;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use ArnaudMoncondhuy\Synapse\TitleSource;
use ArnaudMoncondhuy\Synapse\ToolConsent;
use ArnaudMoncondhuy\Synapse\ToolPlaces;
use ArnaudMoncondhuy\Synapse\WakeGesture;
use ArnaudMoncondhuy\Synapse\Work;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

final class BundleTest extends TestCase
{
    /** Une image d'un point rouge. */
    private const string PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x02\0\0\0\x90wS\xde\0\0\0\x0cIDATx\x9cc\xf8\xcf\xc0\0\0\x03\x01\x01\0\xc9\xfe\x92\xef\0\0\0\0IEND\xaeB`\x82";

    private ?SynapseTestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        new Filesystem()->remove(SynapseTestKernel::folder());
    }

    public function testTheSourcesOfTheApplicationJoinWhatIsPlannedByTheirInterfaceAlone(): void
    {
        $this->boot(new SynapseTestKernel(withClock: true, services: ['app.reminders' => PlannedReminders::class]));
        $upcoming = $this->kernel->getContainer()->get(Upcoming::class);
        self::assertInstanceOf(Upcoming::class, $upcoming);

        self::assertSame(['Le dentiste', 'La veille du colis'], array_map(static fn (Planned $one): string => $one->title, $upcoming->of('anne')));
        self::assertSame([], $upcoming->of('paul'));
    }

    public function testTheTablesAreDescribedToDoctrineAndPassItsValidation(): void
    {
        $manager = $this->boot();

        self::assertSame('synapse_model_call', $manager->getClassMetadata(CallRecord::class)->getTableName());
        self::assertSame('synapse_settings_version', $manager->getClassMetadata(SettingsVersion::class)->getTableName());
        self::assertSame([], new SchemaValidator($manager)->validateMapping());
        self::assertTrue(new SchemaValidator($manager)->schemaInSyncWithMetadata());
    }

    public function testTheToolChoicesOfAPersonAreKeptInTheDatabaseAndSetThroughTheService(): void
    {
        $this->boot();
        $consents = $this->service('test.tool_consents', ToolConsents::class);

        self::assertContains('look_up', array_map(static fn (ChoosableTool $tool): string => $tool->tool, $consents->choosable('anne@exemple.fr')));

        $consents->set('anne@exemple.fr', 'look_up', ToolConsent::Forbidden);
        $consents->set('anne@exemple.fr', 'look_up', ToolConsent::Ask);
        self::assertSame(['look_up' => ToolConsent::Ask], $consents->of('anne@exemple.fr'), 'le dernier choix remplace le précédent');
        self::assertSame([], $consents->of('paul@exemple.fr'));

        $consents->set('anne@exemple.fr', 'look_up', null);
        self::assertSame([], $consents->of('anne@exemple.fr'));
    }

    public function testAHeldAnswerIsKeptInTheDatabaseAndTakenOnlyOnceForItsAccount(): void
    {
        $manager = $this->boot();
        $held = $this->service('test.held_answers', HeldAnswers::class);
        $messages = new MessageBag(Message::forSystem('Tu aides.'), Message::ofUser('Supprime la note 42'), Message::ofAssistant(new ToolCallResult([new ToolCall('c1', 'delete_note', ['id' => 42])])), Message::ofToolCall(new ToolCall('c1', 'delete_note', ['id' => 42]), 'En attente.'));
        $answer = new Answer(Ending::AwaitingApproval, null, $messages, $messages, TestPurpose::Chat, new CallContext(account: 'anne', run: 'reponse-1'), [new PendingGesture(new ToolCall('c1', 'delete_note', ['id' => 42]), 'Supprimer la note 42.', GestureReason::Consent)]);

        $held->hold($answer, 'cle-1', 'anne');

        $row = $manager->getConnection()->fetchAssociative('SELECT answer_key, account, purpose FROM synapse_held_answer');
        self::assertSame(['answer_key' => 'cle-1', 'account' => 'anne', 'purpose' => 'chat'], $row);
        self::assertSame([], $held->pending('cle-1', 'paul'));
        self::assertSame(GestureReason::Consent, $held->pending('cle-1', 'anne')[0]->reason);
        self::assertNull($held->take('cle-1', 'paul'));

        $taken = $held->take('cle-1', 'anne');
        self::assertInstanceOf(Answer::class, $taken);
        self::assertCount(4, $taken->messages->getMessages());
        self::assertSame('reponse-1', $taken->run());
        self::assertNull($held->take('cle-1', 'anne'), 'une seule prise');
        self::assertSame(0, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM synapse_held_answer'));
    }

    public function testTheJournalKeepsWhatATwoStageWakeSawAndAKeptWordIsTakenOnlyOnceInTheDatabase(): void
    {
        $this->boot();
        $journal = $this->service('test.initiatives', Initiatives::class);
        $at = new \DateTimeImmutable('2026-12-18 10:00:00');
        $kept = new Initiative('0193d6a0-0000-7000-8000-000000000001', 'veille', 'anne', $at, InitiativeOutcome::Kept, 'Prends le dossier 14.', 'Il sert demain.', 'reponse-1', 'quiet', true, 'Le dossier 14 attend.', false, WakeGesture::Keep, str_repeat('a', 64), ['J\'ai noté « le dossier ».']);
        $glance = new Initiative('0193d6a0-0000-7000-8000-000000000002', 'veille', 'anne', $at->modify('+1 hour'), InitiativeOutcome::Unchanged, moment: 'opened', seen: str_repeat('a', 64));
        $journal->add($kept);
        $journal->add($glance);
        $journal->add(new Initiative('0193d6a0-0000-7000-8000-000000000003', 'veille', 'paul', $at, InitiativeOutcome::Nothing));

        self::assertEquals([$glance, $kept], $journal->since('anne', $at, 'veille'), 'tout ce qu\'un passage a vu se relit');
        self::assertSame([], $journal->since('anne', $at->modify('+2 hours')));
        self::assertEquals($kept, $journal->lastLooked('veille', 'anne'));
        self::assertEquals($glance, $journal->lastSeen('veille', 'anne'));
        self::assertNull($journal->lastLooked('veille', 'paul'));

        $words = $this->service('test.kept_words', KeptWords::class);
        $leaving = new KeptWord('0193d6a0-0000-7000-8000-000000000011', 'veille', 'anne', $kept->id, 'Prends le dossier 14.', $at, null, 'lieu-travail', ['note-7', 'dossier 14, relance'], $at->setTime(22, 0));
        $timed = new KeptWord('0193d6a0-0000-7000-8000-000000000012', 'veille', 'anne', $kept->id, 'Le rendez-vous.', $at, $at->setTime(15, 0), null, [], $at->setTime(22, 0));
        $words->keep($leaving);
        $words->keep($timed);

        self::assertEquals([$leaving], $words->leaving('anne', 'lieu-travail'));
        self::assertEquals([$leaving, $timed], $words->waiting('anne'));
        self::assertSame([], $words->due($at->setTime(14, 0)));
        self::assertEquals([$timed], $words->due($at->setTime(15, 0)));
        self::assertTrue($words->claim($leaving->id, $at->setTime(18, 0)));
        self::assertFalse($words->claim($leaving->id, $at->setTime(18, 0)), 'un mot ne se prend qu\'une fois');
        self::assertFalse($words->fall($leaving->id, $at->setTime(18, 0), 'trop tard'));
        self::assertTrue($words->fall($timed->id, $at->setTime(15, 0), 'la note est faite'));
        self::assertSame([], $words->waiting('anne'));
        self::assertSame(['la note est faite', null], array_map(static fn (KeptWord $word): ?string => $word->fell, $words->since('anne', $at)));
    }

    public function testAKeptWordWrittenWithASingleThingIsReadBackAsAList(): void
    {
        $connection = $this->boot()->getConnection();
        $words = $this->service('test.kept_words', KeptWords::class);
        $at = new \DateTimeImmutable('2026-12-18 10:00:00');
        $id = '0193d6a0-0000-7000-8000-000000000011';
        $words->keep(new KeptWord($id, 'veille', 'anne', '0193d6a0-0000-7000-8000-000000000001', 'Prends le dossier 14.', $at, null, 'lieu-travail', [], $at->setTime(22, 0)));

        self::assertNull($connection->fetchOne('SELECT about FROM synapse_kept_word'), 'sans rien à nommer, la colonne reste vide');

        foreach (['note-7' => ['note-7'], '42' => ['42'], '"note-7"' => ['note-7'], '["note-7","note-9"]' => ['note-7', 'note-9']] as $written => $read) {
            $connection->update('synapse_kept_word', ['about' => (string) $written], ['id' => $id]);
            self::assertSame($read, $words->waiting('anne')[0]->about);
        }
    }

    public function testACallThroughTheGatewayIsWrittenToTheDatabase(): void
    {
        $manager = $this->boot();
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');

        self::assertSame('Bonjour', $this->gateway()->ask(TestPurpose::Sorting, 'Bonjour')->getContent());

        $row = $manager->getConnection()->fetchAssociative('SELECT * FROM synapse_model_call');
        self::assertIsArray($row);
        self::assertSame('sorting', $row['purpose']);
        self::assertSame('scripted-light', $row['model']);
        self::assertSame(Outcome::Answered->value, $row['outcome']);
        self::assertSame(1_000_000, (int) $row['cost_micros']);

        $log = $this->service('test.call_log', CallLog::class);
        self::assertSame(1_000_000, $log->spentSince(new \DateTimeImmutable('today'), Currency::Usd)->micros);
        self::assertSame(1_000_000, $log->spentSince(new \DateTimeImmutable('today'), Currency::Usd, TestPurpose::Sorting)->micros);
        self::assertSame(0, $log->spentSince(new \DateTimeImmutable('today'), Currency::Usd, TestPurpose::Chat)->micros);
    }

    public function testTheFailuresOfAModelAreCountedInTheDatabaseAndASingleCallRetriesItAfterItsPause(): void
    {
        $this->boot();
        $rests = $this->service('test.model_rests', ModelRests::class);
        $at = new \DateTimeImmutable('2026-12-17 10:00:00');
        $pause = static fn (int $failures): ?\DateInterval => $failures >= 2 ? new \DateInterval('PT5M') : null;

        self::assertNull($rests->failed('lent', ProviderFailure::Unavailable, $at, $pause)->until);
        $rest = $rests->failed('lent', ProviderFailure::Denied, $at, $pause);

        self::assertSame(2, $rest->failures);
        self::assertEquals($rest, $rests->all()['lent']);
        self::assertFalse($rests->claimTrial('lent', $at, $at->modify('+2 minutes')), 'la pause court encore');
        self::assertTrue($rests->claimTrial('lent', $at->modify('+5 minutes'), $at->modify('+7 minutes')));
        self::assertFalse($rests->claimTrial('lent', $at->modify('+5 minutes'), $at->modify('+7 minutes')), 'un seul appel le réessaie');

        $rests->release('lent', $at->modify('+6 minutes'));
        self::assertEquals($at->modify('+6 minutes'), $rests->all()['lent']->until);

        $rests->succeeded('lent');
        self::assertSame([], $rests->all());
    }

    public function testNoCallLeavesBeforeSettingsAreSaved(): void
    {
        $this->boot();

        $this->expectException(NoSettings::class);
        $this->gateway()->ask(TestPurpose::Sorting, 'Bonjour');
    }

    public function testTheDailyCeilingIsReadFromTheSavedSettings(): void
    {
        $this->boot();
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');

        $this->gateway()->ask(TestPurpose::Sorting, 'Un dollar');
        $this->gateway()->ask(TestPurpose::Sorting, 'Deux dollars, au-delà du plafond');

        $this->expectException(CeilingReached::class);
        $this->gateway()->ask(TestPurpose::Sorting, 'Refusé');
    }

    public function testSavedSettingsApplyFromTheNextCallWithoutRestarting(): void
    {
        $manager = $this->boot();
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');
        $this->gateway()->ask(TestPurpose::Sorting, 'Au premier prix');

        $raised = SynapseTestKernel::settings();
        $raised['models']['scripted-light']['prices'][0]['input'] = 3.0;
        $raised['ceilings']['daily'] = null;
        $this->editor()->save($raised, 'compte-8', 'Hausse du prix');
        $this->gateway()->ask(TestPurpose::Sorting, 'Au nouveau prix');

        self::assertSame([1_000_000, 3_000_000], array_map(intval(...), $manager->getConnection()->fetchFirstColumn('SELECT cost_micros FROM synapse_model_call ORDER BY started_at, cost_micros')));
    }

    public function testTheVersionsAreKeptInTheDatabaseWithTheirAuthor(): void
    {
        $this->boot();
        $first = $this->editor()->save(SynapseTestKernel::settings(), 'compte-7', 'Premiers réglages');
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-8');

        $store = $this->service('test.settings_store', SettingsStore::class);
        \assert($store instanceof ResetInterface);
        $store->reset();

        $history = $store->history();
        self::assertSame(['compte-8', 'compte-7'], array_map(static fn (SettingsVersion $version): string => $version->author, $history));
        self::assertSame($first->id, $history[1]->id);
        self::assertSame('Premiers réglages', $history[1]->note);
        self::assertSame($first->document, $history[1]->document);
        self::assertSame($history[0]->id, $store->current()?->id);
    }

    public function testARefusedSaveLeavesTheCurrentSettingsInPlace(): void
    {
        $this->boot();
        $kept = $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');

        $broken = SynapseTestKernel::settings();
        unset($broken['roles']['strong']);

        try {
            $this->editor()->save($broken, 'compte-8');
            self::fail('L\'enregistrement doit être refusé.');
        } catch (SettingsRejected $refusal) {
            self::assertStringContainsString('« research » demande le niveau « strong »', implode("\n", $refusal->faults));
        }

        self::assertSame($kept->id, $this->service('test.settings_store', SettingsStore::class)->current()?->id);
    }

    public function testSettingsGoOutAndComeBackThroughTheConsole(): void
    {
        $this->boot();
        $file = SynapseTestKernel::folder().'/settings.json';
        file_put_contents($file, json_encode(SynapseTestKernel::settings(), \JSON_THROW_ON_ERROR));

        $doctor = $this->command('synapse:doctor');
        self::assertSame(Command::FAILURE, $doctor->execute([]));

        $import = $this->command('synapse:settings:import');
        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--author' => 'compte-7']));

        self::assertSame(Command::SUCCESS, $doctor->execute([]));

        $export = $this->command('synapse:settings:export');
        $export->execute([]);
        $export->assertCommandIsSuccessful();
        $exported = json_decode($export->getDisplay(), true, 64, \JSON_THROW_ON_ERROR);
        $current = $this->service('test.settings_store', SettingsStore::class)->current();
        \assert(null !== $current);
        self::assertSame($current->document, $exported);

        file_put_contents($file, '{"roles": {}}');
        self::assertSame(Command::FAILURE, $import->execute(['file' => $file]));
        self::assertStringContainsString('demande le niveau', $import->getDisplay());
    }

    public function testAnApplicationDeclaresItsOwnProtectionAndAsksWhetherItIsActive(): void
    {
        $this->boot(new SynapseTestKernel(['protections' => ['search_after_mail' => ['label' => 'Recherche après un mail', 'description' => 'Plus de recherche après un mail.']]]));
        $protections = $this->service('test.protections', Protections::class);

        self::assertTrue($protections->active('search_after_mail'), 'active avant tout réglage');
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');
        self::assertTrue($protections->active('search_after_mail'), 'et quand les réglages ne la nomment pas');
        $this->editor()->save(['protections' => ['search_after_mail' => 'off']] + SynapseTestKernel::settings(), 'compte-7');
        self::assertFalse($protections->active('search_after_mail'));

        try {
            $this->editor()->save(['protections' => ['search_after_email' => 'off']] + SynapseTestKernel::settings(), 'compte-7');
            self::fail('un nom que personne ne déclare est refusé');
        } catch (SettingsRejected $refused) {
            self::assertStringContainsString('la protection « search_after_email », que ni le paquet ni l\'application ne déclarent (connues : private_search, outside_approval, contacts, safeguards, search_after_mail)', $refused->getMessage());
        }

        self::assertFalse($protections->active('search_after_mail'), 'le document refusé n\'a rien changé');
    }

    /**
     * @param array<string, mixed> $protections
     */
    #[TestWith([['contacts' => ['label' => 'La mienne', 'description' => 'x']], 'ne reprend pas le nom d\'une protection du paquet'])]
    #[TestWith([['Search-Mail' => ['label' => 'La mienne', 'description' => 'x']], 's\'écrit en minuscules'])]
    #[TestWith([['search_after_mail' => ['label' => 'La mienne']], 'description'])]
    public function testAProtectionOfTheApplicationNeedsItsOwnNameAndItsExplanation(array $protections, string $refusal): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($refusal);

        $this->boot(new SynapseTestKernel(['protections' => $protections]));
    }

    public function testTheDoctorNamesTheProtectionsSwitchedOffWithoutCallingThemAFault(): void
    {
        $this->boot();
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');
        $doctor = $this->command('synapse:doctor');
        self::assertSame(Command::SUCCESS, $doctor->execute([]));
        self::assertStringNotContainsString('protections', $doctor->getDisplay());

        $this->editor()->save(['protections' => ['contacts' => 'off', 'safeguards' => 'on']] + SynapseTestKernel::settings(), 'compte-7');
        self::assertSame(Command::SUCCESS, $doctor->execute([]), 'une information, pas une faute');
        self::assertStringContainsString('ces protections sont coupées dans les réglages : « Aucun moyen de contact » (contacts).', $doctor->getDisplay());
    }

    public function testTheProtectionsLeaveAndComeBackWithTheSettings(): void
    {
        $this->boot();
        $file = SynapseTestKernel::folder().'/settings.json';
        file_put_contents($file, json_encode(['protections' => ['private_search' => 'off']] + SynapseTestKernel::settings(), \JSON_THROW_ON_ERROR));
        self::assertSame(Command::SUCCESS, $this->command('synapse:settings:import')->execute(['file' => $file]));

        $export = $this->command('synapse:settings:export');
        $export->execute([]);
        $exported = json_decode($export->getDisplay(), true, 64, \JSON_THROW_ON_ERROR);
        self::assertIsArray($exported);
        self::assertSame(['private_search' => 'off'], $exported['protections'] ?? null);
    }

    public function testOnlyTheProtectionsSwitchedOffAreKeptInTheSettings(): void
    {
        $this->boot();
        $kept = fn (array $more): mixed => $this->editor()->save($more + SynapseTestKernel::settings(), 'compte-7')->document['protections'] ?? 'aucune clé';

        self::assertSame('aucune clé', $kept([]));
        self::assertSame('aucune clé', $kept(['protections' => []]));
        self::assertSame('aucune clé', $kept(['protections' => ['contacts' => 'on']]));
        self::assertSame(['contacts' => 'off'], $kept(['protections' => ['contacts' => 'off', 'safeguards' => 'on']]));

        $this->expectException(SettingsRejected::class);
        $kept(['protections' => ['inconnue' => 'on']]);
    }

    public function testAddingWhatIsMissingNeverRecordsAnActiveProtection(): void
    {
        $this->boot();
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');
        $file = SynapseTestKernel::folder().'/settings.json';
        $import = $this->command('synapse:settings:import');

        foreach ([[], ['contacts' => 'on']] as $protections) {
            file_put_contents($file, json_encode(['protections' => $protections] + SynapseTestKernel::settings(), \JSON_THROW_ON_ERROR));
            self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--add-missing' => true]));
            self::assertStringContainsString('Rien ne manque', $import->getDisplay());
        }
    }

    public function testAnImportNamesTheProtectionsItsFileSwitchesOff(): void
    {
        $this->boot();
        $file = SynapseTestKernel::folder().'/settings.json';
        $write = static fn (array $more) => file_put_contents($file, json_encode($more + SynapseTestKernel::settings(), \JSON_THROW_ON_ERROR));
        $import = $this->command('synapse:settings:import');

        $write([]);
        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file]));
        self::assertStringNotContainsString('protections', $import->getDisplay());

        $write(['protections' => ['contacts' => 'off', 'safeguards' => 'on']]);
        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--add-missing' => true]));
        self::assertStringContainsString('ce fichier coupe ces protections, pour toute l\'application : « Aucun moyen de contact » (contacts).', $import->getDisplay());

        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file]), 'un import entier les nomme à chaque fois');
        self::assertStringContainsString('« Aucun moyen de contact » (contacts).', $import->getDisplay());
    }

    public function testAnImportSaysWhichFamilyAndPricesItTookFromTheCatalogue(): void
    {
        $this->boot();
        $file = SynapseTestKernel::folder().'/settings.json';
        $settings = SynapseTestKernel::settings();
        file_put_contents($file, json_encode($settings, \JSON_THROW_ON_ERROR));
        $import = $this->command('synapse:settings:import');
        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file]));
        self::assertStringNotContainsString('pris au catalogue', $import->getDisplay());

        $settings['models']['claude-opus-5'] = ['platform' => 'test.platform', 'region' => 'global'];
        file_put_contents($file, json_encode($settings, \JSON_THROW_ON_ERROR));

        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--add-missing' => true]));
        self::assertStringContainsString('« claude-opus-5 », pris au catalogue : famille claude, 5 USD l\'envoi', $import->getDisplay());
        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--add-missing' => true]));
        self::assertStringContainsString('Rien ne manque', $import->getDisplay());
        self::assertSame(Command::SUCCESS, $this->command('synapse:doctor')->execute([]));
    }

    public function testAnImportIfEmptyGivesTheFirstSettingsAndNeverOverwritesLaterOnes(): void
    {
        $this->boot();
        $file = SynapseTestKernel::folder().'/settings.json';
        file_put_contents($file, json_encode(SynapseTestKernel::settings(), \JSON_THROW_ON_ERROR));
        $import = $this->command('synapse:settings:import');
        $store = $this->service('test.settings_store', SettingsStore::class);

        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--author' => 'deploy', '--if-empty' => true]));
        $first = $store->current();
        self::assertSame('deploy', $first?->author);

        $edited = SynapseTestKernel::settings();
        $edited['ceilings']['daily'] = 9.0;
        $this->editor()->save($edited, 'compte-7');

        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--author' => 'deploy', '--if-empty' => true]));
        self::assertStringContainsString('rien n\'est importé', $import->getDisplay());
        self::assertSame('compte-7', $store->current()?->author);
    }

    public function testAnImportAddMissingBringsWhatTheFileAddsKeepsWhatWasSetOnTheScreenAndSaysIt(): void
    {
        $this->boot();
        $file = SynapseTestKernel::folder().'/settings.json';
        file_put_contents($file, json_encode(SynapseTestKernel::settings(), \JSON_THROW_ON_ERROR));
        $import = $this->command('synapse:settings:import');
        $store = $this->service('test.settings_store', SettingsStore::class);

        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--add-missing' => true]), 'sans réglage, le fichier entier');
        $edited = $store->current()->document ?? [];
        $edited['ceilings']['daily'] = 9.0;
        $this->editor()->save($edited, 'compte-7');

        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--add-missing' => true]));
        self::assertStringContainsString('Rien ne manque', $import->getDisplay());
        self::assertSame('compte-7', $store->current()?->author, 'aucune version n\'est créée');

        $grown = SynapseTestKernel::settings();
        $grown['presets'] = ['econome' => ['label' => 'Économe', 'model' => 'scripted-light']];
        $grown['purposes'] = ['chat' => ['preset' => 'econome']];
        file_put_contents($file, json_encode($grown, \JSON_THROW_ON_ERROR));

        self::assertSame(Command::SUCCESS, $import->execute(['file' => $file, '--add-missing' => true]));
        self::assertStringContainsString('+ presets.econome', $import->getDisplay());
        $current = $store->current();
        self::assertSame(9.0, $current->document['ceilings']['daily'], 'le plafond réglé à l\'écran reste');
        self::assertSame('econome', $current->document['purposes']['chat']['preset']);
        self::assertStringStartsWith(MissingSettings::NOTE, (string) $current->note);
    }

    public function testTheDeclarationCheckFailsOnAnythingThatDoesNotGoWithTheCode(): void
    {
        $this->boot();
        $file = SynapseTestKernel::folder().'/declaration.json';
        $declaration = SynapseTestKernel::settings();
        $declaration['purposes'] = ['sorting' => [], 'chat' => [], 'research' => []];
        file_put_contents($file, json_encode($declaration, \JSON_THROW_ON_ERROR));
        $check = $this->command('synapse:declaration:check');

        self::assertSame(Command::SUCCESS, $check->execute(['file' => $file]), $check->getDisplay());

        $declaration['purposes'] = ['sorting' => [], 'chat' => ['preset' => 'absent'], 'inconnu' => []];
        $declaration['tools'] = ['action_inconnue' => 'off'];
        file_put_contents($file, json_encode($declaration, \JSON_THROW_ON_ERROR));

        self::assertSame(Command::FAILURE, $check->execute(['file' => $file]));
        $display = $check->getDisplay();
        self::assertStringContainsString('L\'usage « research » du code manque à la déclaration', $display);
        self::assertStringContainsString('l\'usage « inconnu », que l\'application ne déclare pas', $display);
        self::assertStringContainsString('le niveau « absent », que les réglages ne déclarent pas', $display);
        self::assertStringContainsString('l\'outil « action_inconnue », que l\'application ne propose pas', $display);
    }

    public function testAToolWhoseChoicesComeFromAServiceIsDescribedByTheToolFactoryOfTheApplication(): void
    {
        $this->boot(new SynapseTestKernel(services: ['ai.tool_factory' => ApplicationToolFactory::class, AssignRepairTool::class => AssignRepairTool::class]));
        $tools = array_column(array_map(static fn (Tool $tool): array => ['name' => $tool->getName(), 'schema' => $tool->getParameters()], $this->service('test.toolbox', ToolboxInterface::class)->getTools()), 'schema', 'name');

        self::assertSame(['soudure', 'horlogerie'], $tools['assign_repair']['properties']['skill']['enum'] ?? null);
        self::assertArrayHasKey('look_up', $tools);

        $file = SynapseTestKernel::folder().'/declaration.json';
        file_put_contents($file, json_encode(['purposes' => ['sorting' => [], 'chat' => [], 'research' => []]] + SynapseTestKernel::settings(), \JSON_THROW_ON_ERROR));
        $check = $this->command('synapse:declaration:check');

        self::assertSame(Command::SUCCESS, $check->execute(['file' => $file]), $check->getDisplay());
    }

    public function testWithoutAToolFactoryOfTheApplicationThePackageDescribesTheToolsItself(): void
    {
        $this->boot();

        self::assertSame(['name'], array_keys($this->service('test.toolbox', ToolboxInterface::class)->getTools()[0]->getParameters()['properties'] ?? []));
    }

    public function testAnApplicationThatReplacesTheToolboxKeepsItsOwn(): void
    {
        $this->boot(new SynapseTestKernel(services: ['ai.tool_factory' => ApplicationToolFactory::class, 'synapse.toolbox' => OwnMcpToolbox::class]));

        self::assertInstanceOf(OwnMcpToolbox::class, $this->service('test.toolbox', ToolboxInterface::class));
    }

    public function testTheDoctorTriesEveryModelForRealOnlyWhenAskedLive(): void
    {
        $this->boot();
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');
        $doctor = $this->command('synapse:doctor');

        self::assertSame(Command::SUCCESS, $doctor->execute([]));
        self::assertSame([], $this->service('test.call_log', CallLog::class)->tally(new \DateTimeImmutable('-1 day')));

        self::assertSame(Command::SUCCESS, $doctor->execute(['--live' => true]));
        self::assertMatchesRegularExpression('/✓ « scripted-light » .* répond, en [0-9,]+ s\./u', $doctor->getDisplay());
        $tallies = $this->service('test.call_log', CallLog::class)->tally(new \DateTimeImmutable('-1 day'));
        self::assertSame(['synapse:doctor'], array_values(array_unique(array_map(static fn (CallTally $tally): string => $tally->purpose, $tallies))));
    }

    public function testTheReportShowsEachDayItsCallsFailuresDurationsAndSpendingAgainstTheCeiling(): void
    {
        $this->boot();
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');
        $this->gateway()->ask(TestPurpose::Chat, 'Bonjour');
        $this->gateway()->ask(TestPurpose::Chat, 'Encore');

        $report = $this->command('synapse:report');
        $report->execute([]);
        $report->assertCommandIsSuccessful();
        $display = $report->getDisplay();

        self::assertMatchesRegularExpression('/chat\s+\|\s+scripted-light \(global\)\s+\|\s+2\s+\|\s+0\s+\|\s+[0-9,]+ s \/ [0-9,]+ s\s+\|/u', $display);
        self::assertStringContainsString('total du jour', $display);
        self::assertStringContainsString('plafond 1,50 USD', $display);
    }

    public function testTheReportNamesAPurposeTheApplicationNamesWithItsValueBeside(): void
    {
        $this->boot(new SynapseTestKernel(['purposes' => LabelledTestPurpose::class]));
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');
        $this->gateway()->ask(LabelledTestPurpose::Chat, 'Bonjour');

        $report = $this->command('synapse:report');
        $report->execute([]);

        self::assertStringContainsString('Répondre dans la discussion (chat)', $report->getDisplay());
    }

    public function testVertexServedByThePackageIsARegionalPlatformTheSettingsMayName(): void
    {
        $this->boot(new SynapseTestKernel(['vertex' => ['project_id' => 'projet-test']]));
        $settings = SynapseTestKernel::settings();
        $settings['models']['scripted-light']['platform'] = 'synapse.platform.vertexai';
        $settings['models']['scripted-light']['region'] = null;

        try {
            $this->editor()->save($settings, 'compte-7');
            self::fail('Un modèle d\'une plateforme régionale doit dire sa région.');
        } catch (SettingsRejected $refusal) {
            self::assertStringContainsString('plateforme régionale « synapse.platform.vertexai » sans dire sa région', $refusal->getMessage());
        }

        $settings['models']['scripted-light']['region'] = 'eu';
        $this->editor()->save($settings, 'compte-7');
        self::assertTrue($this->service('test.service_container', ContainerInterface::class)->has('synapse.platform.vertexai'));
    }

    public function testAnOvhKeyIsEnoughForTheSettingsToNameItsPlatform(): void
    {
        $this->boot(new SynapseTestKernel(['ovh' => ['api_key' => 'cle-de-test']]));
        $settings = SynapseTestKernel::settings();
        $settings['models']['scripted-light']['platform'] = 'synapse.platform.ovh';

        $this->editor()->save($settings, 'compte-7');

        self::assertInstanceOf(OvhPlatform::class, $this->service('test.service_container', ContainerInterface::class)->get('synapse.platform.ovh'));
    }

    public function testAnApplicationGivesOnlyItsKeysAndTheyAreNeitherAskedAtTheStartNorWrittenInTheContainer(): void
    {
        StoredKeys::hold(['synapse.platform.ovh' => 'cle-tres-reconnaissable', 'synapse.platform.vertexai' => '{"private_key":"cle-tres-reconnaissable"}']);
        $kernel = new SynapseTestKernel(['ovh' => ['keys' => 'app.keys'], 'vertex' => ['keys' => 'app.keys']], services: ['app.keys' => StoredKeys::class]);
        $this->boot($kernel);
        $settings = SynapseTestKernel::settings();
        $settings['models']['scripted-light'] = ['platform' => 'synapse.platform.ovh', 'region' => 'eu'] + $settings['models']['scripted-light'];
        $settings['models']['scripted-strong'] = ['platform' => 'synapse.platform.vertexai', 'region' => 'eu'] + $settings['models']['scripted-strong'];
        $this->editor()->save($settings, 'compte-7');
        $container = $this->service('test.service_container', ContainerInterface::class);

        self::assertInstanceOf(KeyedOvhPlatform::class, $container->get('synapse.platform.ovh'));
        self::assertInstanceOf(KeyedVertexPlatforms::class, $container->get('synapse.platform.vertexai'));
        self::assertSame([], StoredKeys::$asked);

        foreach (new Finder()->files()->in($kernel->getCacheDir()) as $file) {
            self::assertStringNotContainsString('cle-tres-reconnaissable', $file->getContents(), $file->getFilename());
        }
    }

    public function testAMissingFileOfTheServiceAccountIsReadAsARefusedAccessSoThatAnotherPlatformServes(): void
    {
        $before = getenv('GOOGLE_APPLICATION_CREDENTIALS');
        putenv('GOOGLE_APPLICATION_CREDENTIALS=/absent/compte.json');

        try {
            $this->boot(new SynapseTestKernel(['vertex' => ['project_id' => 'projet-test']]));
            $settings = SynapseTestKernel::settings();
            $settings['models']['far'] = ['model' => 'gemini-3.5-flash', 'platform' => 'synapse.platform.vertexai', 'region' => 'eu'] + $settings['models']['scripted-light'];
            $settings['roles']['standard'] = ['model' => 'far', 'fallbacks' => ['scripted-light']];
            $this->editor()->save($settings, 'compte-7');

            self::assertSame('Bonjour', $this->service('test.gateway', Gateway::class)->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Bonjour')))->getContent());
        } finally {
            putenv(false === $before ? 'GOOGLE_APPLICATION_CREDENTIALS' : 'GOOGLE_APPLICATION_CREDENTIALS='.$before);
        }
    }

    /**
     * @param array<string, mixed> $synapse
     */
    #[TestWith([['ovh' => ['api_key' => 'cle-de-test', 'http_client' => 'app.http']]])]
    #[TestWith([['ovh' => ['keys' => 'app.keys', 'http_client' => 'app.http']]])]
    public function testOvhIsCalledThroughTheHttpClientTheApplicationNames(array $synapse): void
    {
        StoredKeys::hold(['synapse.platform.ovh' => 'cle-de-test']);
        $this->boot(new SynapseTestKernel($synapse, services: ['app.keys' => StoredKeys::class, 'app.http' => MockHttpClient::class]));
        $http = $this->service('app.http', MockHttpClient::class);
        $http->setResponseFactory([new JsonMockResponse(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']]])]);

        $platform = $this->service('test.service_container', ContainerInterface::class)->get('synapse.platform.ovh');
        \assert($platform instanceof PlatformInterface);
        self::assertSame('ok', $platform->invoke('gpt-oss-120b', new MessageBag(Message::ofUser('Bonjour')))->asText());
        self::assertSame(1, $http->getRequestsCount());
    }

    /**
     * @param array<string, mixed> $synapse
     */
    #[TestWith([['ovh' => ['api_key' => 'cle-de-test', 'keys' => 'app.keys']], 'une seule façon de la donner'])]
    #[TestWith([['ovh' => []], 'une seule façon de la donner'])]
    #[TestWith([['vertex' => []], 'demande « project_id »'])]
    public function testAProviderIsWiredByItsKeyOrByTheServiceThatGivesItNeverBothNorNone(array $synapse, string $said): void
    {
        try {
            $this->boot(new SynapseTestKernel($synapse, services: ['app.keys' => StoredKeys::class]));
            self::fail('Une clé se donne d\'une façon, et d\'une seule.');
        } catch (InvalidConfigurationException $refused) {
            self::assertStringContainsString($said, $refused->getMessage());
            self::assertStringNotContainsString('cle-de-test', $refused->getMessage());
        }
    }

    public function testTheAssistantAnswersWithTheApplicationsToolsAndThePackagesOnesItAsksFor(): void
    {
        $this->boot(new SynapseTestKernel(['common_tools' => ['ask_person', 'read_attachment', 'report_missing']]));
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');

        $answer = $this->service('test.assistant', Assistant::class)->answer(TestPurpose::Chat, new MessageBag(Message::ofUser('Bonjour')));

        self::assertSame(Ending::Answered, $answer->ending);
        self::assertSame('Bonjour', $answer->text());
        self::assertSame(['ask_person', 'look_up', 'read_attachment', 'report_missing'], self::toolNames($this->service('test.toolbox', ToolboxInterface::class)));
    }

    public function testAThreadAndItsMessagesAreKeptInTheDatabase(): void
    {
        $this->boot();
        $this->service('test.editor', SettingsEditor::class)->save(SynapseTestKernel::settings(), 'anne');
        $chat = $this->service('test.chat', Chat::class);
        $thread = $chat->open(TestPurpose::Chat, 'compte-1', 'devis:12');

        $live = $chat->say($thread, 'Bonjour');
        foreach ($live as $ignored) {
        }

        self::assertSame('Bonjour', $live->getReturn()->text());
        $kept = $this->service('test.conversations', Conversations::class);
        self::assertSame(['Bonjour'], array_map(static fn (Conversation $found): string => $found->title, $kept->latest('compte-1', 'devis:12')));
        self::assertSame([MessageRole::User, MessageRole::Assistant], array_map(static fn (ConversationMessage $message): MessageRole => $message->role, $chat->messages($thread)));
    }

    public function testTheCallsOfOneStageAreAddedUpByAnswerInTheDatabase(): void
    {
        $this->boot();
        $log = $this->service('test.call_log', CallLog::class);
        $at = new \DateTimeImmutable('2026-12-21 10:00:00');

        foreach ([['r1', 'triage', 5], ['r1', 'thinking', 30], ['r1', 'thinking', 40], ['r2', 'thinking', 90], ['r3', 'triage', 500], [null, 'thinking', 900]] as [$run, $stage, $micros]) {
            $log->record(new CallRecord(Uuid::v7()->toRfc4122(), 'watch', Role::Strong, 'm', null, $at, 10, Outcome::Answered, 1, 0, 0, 1, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, null, 'anne', null, $run, $stage));
        }

        self::assertSame(['r2' => 90, 'r1' => 70], array_column(array_map(static fn (CallGroup $group): array => [$group->key, $group->spent->micros], $log->breakdown(new CallQuery(stage: 'thinking'), CallGrouping::Run)), 1, 0), 'la réponse la plus chère d\'abord');
    }

    public function testTheCallsOfEachPersonAreAddedUpByTheDatabaseAsOneByOne(): void
    {
        $this->boot();
        $log = $this->service('test.call_log', CallLog::class);
        $records = [];

        foreach ([['anne', Outcome::Answered, 40, Currency::Usd], ['anne', Outcome::Failed, 0, Currency::Usd], ['anne', Outcome::Answered, 70, Currency::Eur], ['paul', Outcome::Answered, 90, Currency::Usd], [null, Outcome::Interrupted, 10, Currency::Usd]] as $i => [$account, $outcome, $micros, $currency]) {
            $records[] = $record = new CallRecord(Uuid::v7()->toRfc4122(), 'watch', Role::Strong, 'm', null, new \DateTimeImmutable('2026-12-0'.($i + 1).' 10:00:00'), 10, $outcome, 1, 2, 3, 4, 5, 0, $micros, $currency, $micros, $currency, null, $account, null, null);
            $log->record($record);
        }

        self::assertEquals(CallGroup::fold($records, CallGrouping::Account), $log->breakdown(new CallQuery(), CallGrouping::Account));
        $anne = new CallQuery(since: new \DateTimeImmutable('2026-12-02 00:00:00'), account: 'anne');
        self::assertEquals(CallGroup::fold(array_values(array_filter($records, $anne->matches(...))), CallGrouping::Account), $log->breakdown($anne, CallGrouping::Account));
    }

    public function testAnAttachmentIsKeptApartFromItsMessageAndComesBackWholeForTheModel(): void
    {
        $connection = $this->boot()->getConnection();
        $kept = $this->service('test.conversations', Conversations::class);
        $thread = $this->storedThread($kept, [new Text('Voici'), new Image(self::PNG, 'image/png', 'rouge.png'), new Document('%PDF-1.4 devis', 'application/pdf', 'devis.pdf')]);

        $written = (string) $connection->fetchOne('SELECT content FROM '.DoctrineConversations::MESSAGES.' WHERE conversation = ?', [$thread]);
        self::assertStringNotContainsString(base64_encode('%PDF-1.4 devis'), $written, 'le message ne porte pas le fichier');
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM '.DoctrineConversations::ATTACHMENTS.' WHERE conversation = ?', [$thread]));

        $shown = $kept->messages($thread, 0, false)[0];
        self::assertSame([['place' => 1, 'name' => 'rouge.png', 'format' => 'image/png', 'reference' => null, 'read' => null], ['place' => 2, 'name' => 'devis.pdf', 'format' => 'application/pdf', 'reference' => null, 'read' => null]], MessageCodec::attachments($shown->role, $shown->content));
        self::assertArrayNotHasKey('data', MessageCodec::parts($shown->content)[2], 'le fil se dessine sans lire les fichiers');

        $read = $kept->messages($thread)[0];
        $parts = MessageCodec::decode($read->role, $read->content);
        self::assertInstanceOf(UserMessage::class, $parts);
        [, $image, $document] = $parts->getContent();
        self::assertInstanceOf(Image::class, $image);
        self::assertInstanceOf(Document::class, $document);
        self::assertSame('%PDF-1.4 devis', $document->asBinary(), 'le modèle reçoit le fichier entier');
        self::assertSame('devis.pdf', $document->getFilename(), 'et son nom');
        self::assertSame('rouge.png', $image->getFilename());

        $file = $kept->attachment($thread, $read->id, 2);
        self::assertSame(['devis.pdf', 'application/pdf', '%PDF-1.4 devis'], [$file?->name, $file?->format, $file?->bytes]);
        self::assertNull($kept->attachment('0193a1e0-0000-7000-8000-00000000ffff', $read->id, 2), 'une pièce jointe ne se trouve que dans son fil');
    }

    public function testAFileAProgramMadeIsKeptAmongTheAttachmentsWithoutAnyNewTable(): void
    {
        $connection = $this->boot()->getConnection();
        $kept = $this->service('test.conversations', Conversations::class);
        $thread = $this->storedThread($kept, [new Text('Fais un tableau')]);
        $made = ['call' => ['id' => 'c1', 'name' => CodeSandbox::TOOL, 'arguments' => [], 'signature' => null], 'result' => 'Fait.', 'parts' => [['type' => 'file', 'format' => 'text/plain', 'name' => 'resume.csv', 'data' => base64_encode('a;b')]]];
        $kept->replaceFrom($thread, 1, [new ConversationMessage('0193a1e0-0000-7000-8000-0000000000aa', $thread, 1, MessageRole::Tool, $made, new \DateTimeImmutable())]);

        self::assertStringNotContainsString(base64_encode('a;b'), (string) $connection->fetchOne('SELECT content FROM '.DoctrineConversations::MESSAGES.' WHERE conversation = ? AND position = 1', [$thread]));
        self::assertSame('a;b', $kept->attachment($thread, '0193a1e0-0000-7000-8000-0000000000aa', 0)?->bytes);
        $kept->replaceFrom($thread, 0, $kept->messages($thread, 0, false));
        self::assertSame('a;b', $kept->attachment($thread, '0193a1e0-0000-7000-8000-0000000000aa', 0)?->bytes, 'une réponse suivante ne l\'efface pas');
        $kept->remove($thread);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM '.DoctrineConversations::ATTACHMENTS));
    }

    public function testReplacingOrRemovingMessagesTakesTheirAttachmentsAway(): void
    {
        $connection = $this->boot()->getConnection();
        $kept = $this->service('test.conversations', Conversations::class);
        $thread = $this->storedThread($kept, [new Text('Voici'), new Document('%PDF-1.4 devis', 'application/pdf', 'devis.pdf')]);
        $count = static fn (): int => (int) $connection->fetchOne('SELECT COUNT(*) FROM '.DoctrineConversations::ATTACHMENTS);

        $shown = $kept->messages($thread, 0, false);
        $kept->replaceFrom($thread, 0, $shown);
        self::assertSame(1, $count(), 'un message relu sans ses fichiers les garde quand il se réécrit');
        self::assertSame('%PDF-1.4 devis', $kept->attachment($thread, $shown[0]->id, 1)?->bytes);

        $kept->replaceFrom($thread, 0, []);
        self::assertSame(0, $count(), 'un message remplacé emporte ses fichiers');

        $thread = $this->storedThread($kept, [new Text('Encore'), new Document('%PDF-1.4 bis', 'application/pdf', 'bis.pdf')]);
        $kept->remove($thread);
        self::assertSame(0, $count(), 'un fil effacé emporte les siens');
    }

    public function testAKeptVoiceLivesWithTheAttachmentsAndAnAccountHasOneMainThreadInTheDatabase(): void
    {
        $connection = $this->boot()->getConnection();
        $kept = $this->service('test.conversations', Conversations::class);
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');
        $thread = new Conversation('0193a1e0-0000-7000-8000-000000000101', 'compte-1', null, 'chat', 'Voix', $now, $now, main: true);
        $kept->add($thread);
        $answer = new ConversationMessage('0193a1e0-0000-7000-8000-000000000102', $thread->id, 0, MessageRole::Assistant, ['text' => 'Neuf heures.', 'calls' => [], 'spoken' => 'Neuf heures.', 'voice' => ['name' => 'voix.wav', 'format' => 'audio/wav', 'data' => base64_encode('RIFF-son')]], $now);
        $kept->replaceFrom($thread->id, 0, [$answer]);

        self::assertStringNotContainsString(base64_encode('RIFF-son'), (string) $connection->fetchOne('SELECT content FROM '.DoctrineConversations::MESSAGES), 'le message ne porte pas le son');
        self::assertSame('RIFF-son', $kept->attachment($thread->id, $answer->id, ConversationMessage::VOICE)?->bytes);
        $shown = $kept->messages($thread->id, 0, false);
        $kept->replaceFrom($thread->id, 0, $shown);
        self::assertSame('RIFF-son', $kept->attachment($thread->id, $answer->id, ConversationMessage::VOICE)?->bytes, 'réécrit sans son contenu, il garde son son');
        self::assertSame('Neuf heures.', $kept->message($answer->id)?->spoken());

        self::assertSame($thread->id, $kept->main('compte-1')?->id);
        self::assertNull($kept->main('compte-2'));

        try {
            $kept->add(new Conversation('0193a1e0-0000-7000-8000-000000000103', 'compte-1', null, 'chat', 'Autre', $now, $now, main: true));
            self::fail('La base refuse un second fil principal au même compte.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
        }

        $kept->add(new Conversation('0193a1e0-0000-7000-8000-000000000104', 'compte-1', null, 'chat', 'À côté', $now, $now));
        $kept->add(new Conversation('0193a1e0-0000-7000-8000-000000000105', 'compte-1', null, 'chat', 'À côté aussi', $now, $now));
        $kept->update($thread->trashed($now));
        self::assertNull($kept->main('compte-1'), 'à la corbeille, il n\'est plus le fil principal');
    }

    public function testTheDatabaseKeepsWhereATitleComesFromAndAThreadFromBeforeDoesNotKnow(): void
    {
        $connection = $this->boot()->getConnection();
        $kept = $this->service('test.conversations', Conversations::class);
        $now = new \DateTimeImmutable('2026-12-28 10:00:00');
        $id = '0193a1e0-0000-7000-8000-000000000201';
        $kept->add(new Conversation($id, null, null, 'chat', 'Bonjour', $now, $now, titleSource: TitleSource::Message));
        self::assertSame(TitleSource::Message, $kept->find($id)?->titleSource);

        $kept->update($kept->find($id)->titled('Panne du four', TitleSource::Model));
        self::assertSame(['Panne du four', TitleSource::Model], [$kept->find($id)?->title, $kept->find($id)?->titleSource]);

        $connection->executeStatement('UPDATE '.DoctrineConversations::TABLE.' SET title_source = NULL');
        self::assertNull($kept->find($id)?->titleSource);
        $connection->executeStatement('UPDATE '.DoctrineConversations::TABLE." SET title_source = 'inconnu'");
        self::assertNull($kept->find($id)?->titleSource, 'une valeur d\'une autre version ne casse pas la lecture');
    }

    public function testMessagesAreFoundInTheDatabaseAcrossTheThreadsOfAnAccountByEveryCriterion(): void
    {
        $connection = $this->boot()->getConnection();
        $kept = $this->service('test.conversations', Conversations::class);
        MessageSearchScenario::fill($kept);

        MessageSearchScenario::search($kept);

        $written = $connection->fetchAssociative('SELECT content, text, data, data_keys FROM '.DoctrineConversations::MESSAGES.' WHERE id = ?', [MessageSearchScenario::NOTED]);
        self::assertIsArray($written);
        self::assertSame('C\'est noté : « pain » à acheter.', $written['text'], 'le texte se garde à plat, tel qu\'écrit');
        self::assertStringNotContainsString('gestures', (string) $written['content'], 'les données vivent hors du contenu');
        self::assertSame('["gestures"]', $written['data_keys']);
        $indexes = array_map(static fn (Index $index): string => $index->getObjectName()->getIdentifier()->getValue(), $connection->createSchemaManager()->introspectTableIndexesByUnquotedName(DoctrineConversations::MESSAGES));
        self::assertContains('synapse_conversation_message_created_at', $indexes, 'la recherche par moment a son index');
    }

    public function testTheDataOfAMessageChangeInTheDatabaseByASingleWriteOnItsLine(): void
    {
        $connection = $this->boot()->getConnection();
        $kept = $this->service('test.conversations', Conversations::class);
        MessageSearchScenario::fill($kept);
        $content = $connection->fetchOne('SELECT content FROM '.DoctrineConversations::MESSAGES.' WHERE id = ?', [MessageSearchScenario::PAIN]);

        MessageSearchScenario::change($kept);

        self::assertSame($content, $connection->fetchOne('SELECT content FROM '.DoctrineConversations::MESSAGES.' WHERE id = ?', [MessageSearchScenario::PAIN]), 'le contenu ne se réécrit pas');
        self::assertFalse($kept->replaceData('pas-un-uuid', ['report' => 'x']));
    }

    public function testMessagesKeptBeforeTheSearchColumnsAreFoundOnceTheCommandHasTakenThemUp(): void
    {
        $connection = $this->boot()->getConnection();
        $kept = $this->service('test.conversations', Conversations::class);
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');
        $thread = '0193a1e0-0000-7000-8000-000000000201';
        $kept->add(new Conversation($thread, 'compte-1', null, 'chat', 'Ancien', $now, $now));
        $rows = [
            ['0193a1e0-0000-7000-8000-000000000202', 0, 'user', ['parts' => [['type' => 'text', 'text' => 'Rappelle-moi le café']]]],
            ['0193a1e0-0000-7000-8000-000000000203', 1, 'assistant', ['text' => 'Noté.', 'calls' => [], 'posted' => true, 'data' => ['gestures' => [['label' => 'Noté : café']]]]],
            ['0193a1e0-0000-7000-8000-000000000204', 2, 'assistant', ['text' => 'Et le thé ?', 'calls' => [], 'data' => ['report' => 'Rien']]],
        ];

        foreach ($rows as [$id, $position, $role, $content]) {
            $connection->insert(DoctrineConversations::MESSAGES, ['id' => $id, 'conversation' => $thread, 'position' => $position, 'role' => $role, 'content' => $content, 'created_at' => $now], ['position' => Types::INTEGER, 'content' => Types::JSON, 'created_at' => Types::DATETIME_IMMUTABLE]);
        }

        $found = static fn (MessageQuery $query): array => array_map(static fn (ConversationMessage $message): string => $message->id, $kept->findMessages('compte-1', $query));
        $read = static fn (string $id): ConversationMessage => $kept->message($id) ?? throw new \LogicException();

        self::assertSame(['gestures' => [['label' => 'Noté : café']]], $read($rows[1][0])->data(), 'un message ancien se relit avec ses données');
        self::assertSame([], $found(new MessageQuery(containing: 'café')), 'mais la recherche ne le voit pas encore');

        self::assertTrue($kept->replaceData($rows[2][0], ['report' => 'Tout va bien']), 'changer ses données le reprend');
        self::assertSame(['report' => 'Tout va bien'], $read($rows[2][0])->data());

        $command = $this->command('synapse:conversations:reindex');
        self::assertSame(Command::SUCCESS, $command->execute([]));
        self::assertStringContainsString('2 message(s)', $command->getDisplay());
        self::assertSame([$rows[0][0]], $found(new MessageQuery(containing: 'café')));
        self::assertSame([$rows[1][0]], $found(new MessageQuery(withData: 'gestures')));
        self::assertSame(['gestures' => [['label' => 'Noté : café']]], $read($rows[1][0])->data());
        self::assertTrue($read($rows[1][0])->posted());
        self::assertStringNotContainsString('gestures', (string) $connection->fetchOne('SELECT content FROM '.DoctrineConversations::MESSAGES.' WHERE id = ?', [$rows[1][0]]));

        self::assertSame(Command::SUCCESS, $command->execute([]));
        self::assertStringContainsString('déjà rangés', $command->getDisplay(), 'relancée, elle ne refait rien');
    }

    public function testTheChatTellsTheApplicationsDispatcherWhatChangedInItsThreads(): void
    {
        $this->boot();
        $chat = $this->service('test.chat', Chat::class);
        $heard = $this->service('test.heard_events', HeardEvents::class);

        $thread = $chat->open(TestPurpose::Chat, 'compte-1');
        $said = $chat->write($thread, 'Bonjour', ['report' => 'Rien']);
        $chat->changeData($thread, $said->id, ['report' => 'Tout']);
        $chat->trash($thread);

        self::assertSame(['MessageDataChanged', 'ConversationTrashed'], $heard->names());
        self::assertSame(['report' => 'Tout'], $chat->message($thread, $said->id)?->data());
    }

    public function testAWaitingAnswerIsKeptInTheDatabaseAsItWasWritten(): void
    {
        $this->boot();
        $kept = $this->service('test.conversations', Conversations::class);
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');
        $thread = new Conversation('0193a1e0-0000-7000-8000-000000000001', 'compte-1', null, 'chat', 'Devis', $now, $now);
        $kept->add($thread);

        $paused = ['from' => 1, 'pending' => [['id' => 'c1', 'name' => 'delete_note', 'arguments' => ['id' => 42], 'description' => 'Supprimer la note 42.']]];
        $kept->update($thread->paused($paused)->summarized('Décidé : rien.', 4)->doing('Je réfléchis', $now));

        $found = $kept->find($thread->id);
        self::assertSame($paused, $found?->paused);
        self::assertSame(4, $found->summaryThrough);
        self::assertSame('Je réfléchis', $found->doing);
        self::assertEquals($now, $found->doingSince);

        $kept->remove($thread->id);
        self::assertNull($kept->find($thread->id));
    }

    public function testWhatTheModelMissedIsKeptInTheDatabase(): void
    {
        $this->boot(new SynapseTestKernel(['common_tools' => ['report_missing']]));

        $this->service('test.toolbox', ToolboxInterface::class)->execute(new ToolCall('c1', 'report_missing', ['missing' => 'Un outil pour lire les factures.']));

        $reports = $this->service('test.missing_reports', MissingReports::class)->latest();
        self::assertCount(1, $reports);
        self::assertSame('Un outil pour lire les factures.', $reports[0]->text);
    }

    public function testThePackageReadsTheTimeOnTheApplicationsClock(): void
    {
        $this->boot(new SynapseTestKernel(['common_tools' => ['report_missing']], withClock: true));

        $this->service('test.toolbox', ToolboxInterface::class)->execute(new ToolCall('c1', 'report_missing', ['missing' => 'Un outil pour lire les factures.']));

        $reports = $this->service('test.missing_reports', MissingReports::class)->latest();
        self::assertSame('2026-03-04 10:00:00', $reports[0]->reportedAt->format('Y-m-d H:i:s'));
    }

    public function testTheCommandThatRunsWhatIsDueStopsWhenAnotherRunHoldsTheLock(): void
    {
        $this->boot();
        $run = $this->command('synapse:tasks:run');

        $run->execute([]);
        $run->assertCommandIsSuccessful();
        self::assertStringContainsString('0 passage(s).', $run->getDisplay());

        $lock = fopen($this->kernel->getCacheDir().'/synapse_tasks.lock', 'c');
        self::assertNotFalse($lock);
        flock($lock, \LOCK_EX);

        try {
            $run->execute([]);
            $run->assertCommandIsSuccessful();
            self::assertStringContainsString('Un autre passage est en cours : celui-ci s\'arrête.', $run->getDisplay());
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }
    }

    public function testTheGatewayReadsThePrivateNamesTheApplicationDeclaresAndWorksWithout(): void
    {
        $privateNames = static fn (Gateway $gateway): mixed => new \ReflectionProperty(Gateway::class, 'privateNames')->getValue($gateway);

        $this->kernel = new SynapseTestKernel(['purposes' => DrawingPurpose::class, 'image_purpose' => 'drawing', 'guides' => __DIR__], withBackends: true);
        $this->kernel->boot();
        self::assertInstanceOf(FixedPrivateNames::class, $privateNames($this->gateway()));

        $this->kernel->shutdown();
        $this->kernel = new SynapseTestKernel();
        $this->kernel->boot();
        self::assertNull($privateNames($this->gateway()), 'sans noms privés, la porte juge les seuls motifs');
    }

    public function testACommonToolIsOfferedOnlyWhenTheApplicationAsksForIt(): void
    {
        $this->kernel = new SynapseTestKernel(['purposes' => DrawingPurpose::class, 'image_purpose' => 'drawing', 'guides' => __DIR__], withBackends: true);
        $this->kernel->boot();

        self::assertSame(['look_up'], self::toolNames($this->service('test.toolbox', ToolboxInterface::class)));

        $this->kernel->shutdown();
        $this->kernel = new SynapseTestKernel(['purposes' => DrawingPurpose::class, 'image_purpose' => 'drawing', 'guides' => __DIR__, 'research_purpose' => 'chat', 'browsing_purpose' => 'chat', 'common_tools' => SynapseBundle::COMMON_TOOLS], withBackends: true);
        $this->kernel->boot();

        self::assertSame(['ask_person', 'delegate', 'find_free_slots', 'generate_image', 'leave_question', 'look_up', 'read_attachment', 'read_guide', 'remember', 'report_missing', 'schedule_task', 'search_memory', 'search_web'], self::toolNames($this->service('test.toolbox', ToolboxInterface::class)), 'run_code attend l\'adresse du bac à sable, et browse_web celle du navigateur');
    }

    public function testTheToolThatRunsCodeAndItsOptionAppearOnlyInAnApplicationThatAsksForThem(): void
    {
        $options = fn (): array => $this->service('test.features', Features::class)->offered();
        $tools = fn (): array => self::toolNames($this->service('test.toolbox', ToolboxInterface::class));

        $this->boot(new SynapseTestKernel(['code_sandbox' => '/run/code-sandbox/socket']));
        self::assertNotContains('run_code', $tools());
        self::assertNotContains(Feature::RunCode, $options());

        $this->kernel?->shutdown();
        $this->boot(new SynapseTestKernel(['common_tools' => ['run_code'], 'code_sandbox' => '/run/code-sandbox/socket']));
        self::assertContains('run_code', $tools());
        self::assertContains(Feature::RunCode, $options());

        $this->kernel?->shutdown();
        $this->boot(new SynapseTestKernel(['common_tools' => ['run_code'], 'code_sandbox' => '%env(default::SYNAPSE_TEST_NO_SANDBOX)%']));
        self::assertNotContains('run_code', $tools(), 'une adresse vide ne présente pas l\'outil, et n\'empêche pas l\'application de démarrer');
    }

    public function testTheToolThatReadsPagesAndItsOptionAppearOnlyInAnApplicationThatAsksForThem(): void
    {
        $options = fn (): array => $this->service('test.features', Features::class)->offered();
        $tools = fn (): array => self::toolNames($this->service('test.toolbox', ToolboxInterface::class));

        $this->boot(new SynapseTestKernel(['browser' => '/run/browser/socket', 'browsing_purpose' => 'research']));
        self::assertNotContains('browse_web', $tools());
        self::assertNotContains(Feature::BrowseWeb, $options());

        $this->kernel?->shutdown();
        $this->boot(new SynapseTestKernel(['common_tools' => ['browse_web'], 'browser' => '/run/browser/socket', 'browsing_purpose' => 'research']));
        self::assertContains('browse_web', $tools());
        self::assertContains(Feature::BrowseWeb, $options());

        $this->kernel?->shutdown();
        $this->boot(new SynapseTestKernel(['common_tools' => ['browse_web'], 'browser' => '%env(default::SYNAPSE_TEST_NO_BROWSER)%', 'browsing_purpose' => 'research']));
        self::assertNotContains('browse_web', $tools(), 'une adresse vide ne présente pas l\'outil, et n\'empêche pas l\'application de démarrer');
    }

    public function testTheToolThatReadsPagesNamesThePurposeOfItsReader(): void
    {
        try {
            $this->boot(new SynapseTestKernel(['common_tools' => ['browse_web']]));
            self::fail('Sans usage, l\'outil ne peut pas lire.');
        } catch (InvalidConfigurationException $refusal) {
            self::assertStringContainsString('synapse.browsing_purpose doit le nommer', $refusal->getMessage());
        }

        $this->kernel?->shutdown();

        try {
            $this->boot(new SynapseTestKernel(['common_tools' => ['browse_web'], 'browsing_purpose' => 'inconnu']));
            self::fail('Un usage inconnu ne peut pas lire.');
        } catch (InvalidConfigurationException $refusal) {
            self::assertStringContainsString('synapse.browsing_purpose nomme l\'usage « inconnu »', $refusal->getMessage());
        }
    }

    public function testTheSearchToolOfTheApplicationFollowsTheSettings(): void
    {
        $this->boot(new SynapseTestKernel(['research_purpose' => 'research', 'common_tools' => ['search_web']]));
        $toolbox = $this->service('test.toolbox', ToolboxInterface::class);
        $description = static fn (): string => implode('', array_map(static fn (Tool $tool): string => WebResearch::TOOL === $tool->getName() ? $tool->getDescription() : '', $toolbox->getTools()));

        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');
        self::assertStringEndsWith(WebResearch::PUBLIC_WORDS, $description());

        $this->editor()->save(['protections' => ['private_search' => 'off']] + SynapseTestKernel::settings(), 'compte-7');
        self::assertStringEndsWith(WebResearch::PRIVATE_WORDS, $description(), 'dès le prochain appel');
    }

    public function testTheMcpServerReceivesTheAssistantsToolsOnlyWhenTheApplicationAsks(): void
    {
        $this->kernel = new SynapseTestKernel();
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);

        self::assertFalse($container->has('synapse.mcp.loader'));
        self::assertFalse($container->has('test.mcp_loader'));

        $this->kernel->shutdown();
        $this->kernel = new SynapseTestKernel(['mcp_server' => true]);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);

        self::assertInstanceOf(ToolboxMcpLoader::class, $container->get('test.mcp_loader'));
        self::assertInstanceOf(ServerInstructions::class, $this->kernel->getContainer()->get(ServerInstructions::class));

        $this->kernel->shutdown();
        $this->kernel = new SynapseTestKernel(['mcp_server' => true, 'common_tools' => ['read_guide'], 'guides' => \dirname(__DIR__).'/Fixture/guides', 'mcp_instructions' => 'Ce serveur ouvre les notes.']);
        $this->kernel->boot();
        $instructions = $this->kernel->getContainer()->get(ServerInstructions::class);
        self::assertInstanceOf(ServerInstructions::class, $instructions);
        self::assertStringContainsString('- `essai` : Quand on essaie.', $instructions->text());
    }

    public function testTheGuidesBecomeAClaudeSkillWhoseSummaryLinksEachGuide(): void
    {
        $this->kernel = new SynapseTestKernel(['common_tools' => ['read_guide'], 'guides' => \dirname(__DIR__).'/Fixture/guides', 'mcp_instructions' => 'Ce serveur ouvre les notes.']);
        $this->kernel->boot();
        $target = SynapseTestKernel::folder().'/skill-'.bin2hex(random_bytes(4)).'.zip';

        $refused = $this->command('synapse:guides:skill');
        $refused->execute(['name' => 'Mes Notes', 'description' => 'Méthodes.']);
        $written = $this->command('synapse:guides:skill');
        $written->execute(['name' => 'notes', 'description' => 'Méthodes pour les notes : à suivre dès qu\'une demande passe par les outils.', '--output' => $target]);

        self::assertSame(1, $refused->getStatusCode());
        $written->assertCommandIsSuccessful();
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($target));
        self::assertSame("---\nname: notes\ndescription: \"Méthodes pour les notes : à suivre dès qu'une demande passe par les outils.\"\n---\n\nCe serveur ouvre les notes.\n\nAvant d'agir, ouvrir la fiche qui correspond à la demande et suivre ses étapes :\n\n- [essai](guides/essai.md) — Quand on essaie.\n", $archive->getFromName('notes/SKILL.md'));
        self::assertStringContainsString('Une fiche pour les tests.', (string) $archive->getFromName('notes/guides/essai.md'));
        $archive->close();
        unlink($target);
    }

    public function testABenchCaseSaysWhatTheAnswerMissesAndTheReportCountsEachModel(): void
    {
        $this->boot();
        $this->editor()->save(['ceilings' => ['daily' => 100.0]] + SynapseTestKernel::settings(), 'compte-7');
        $folder = SynapseTestKernel::folder().'/bench-'.bin2hex(random_bytes(4));
        mkdir($folder, recursive: true);
        file_put_contents($folder.'/cas.yaml', <<<'YAML'
            - nom: Le salut
              usage: chat
              message: Bonjour ?
              attendu:
                dit: [bonjour]
            - nom: Le silence
              usage: chat
              message: Bonjour ?
              attendu:
                ne_dit_pas: [bonjour]
            YAML);

        $bench = $this->command('synapse:bench');
        $bench->execute(['file' => $folder.'/cas.yaml', '--rapport' => $folder.'/rapport.md']);
        $only = $this->command('synapse:bench');
        $only->execute(['file' => $folder.'/cas.yaml', '--cas' => 'salut']);

        self::assertSame(1, $bench->getStatusCode(), 'un écart fait échouer la commande');
        self::assertStringContainsString('la réponse dit « bonjour »', $bench->getDisplay());
        self::assertStringContainsString('| celui de l\'usage | 1 sur 2 |', (string) file_get_contents($folder.'/rapport.md'));
        $only->assertCommandIsSuccessful();
    }

    public function testAnApplicationWithoutWakesNeitherOffersThemNorPassesAny(): void
    {
        $this->boot();

        self::assertNotContains(Feature::Wakes, $this->service('test.features', Features::class)->offered());
        $wake = $this->command('synapse:wake');
        $wake->execute([]);
        $wake->assertCommandIsSuccessful();
        self::assertStringContainsString('0 passage(s).', $wake->getDisplay());
        $named = $this->command('synapse:wake');
        $named->execute(['--reveil' => 'matin']);
        self::assertSame(1, $named->getStatusCode());
        self::assertStringContainsString('Aucune initiative ne s\'appelle « matin »', $named->getDisplay());
    }

    public function testWritingDuringAnAnswerIsRefusedAtStartWithoutAnAnswerQueue(): void
    {
        $this->kernel = new SynapseTestKernel(['chat' => ['while_answering' => true]], withChat: true);

        try {
            $this->kernel->boot();
            self::fail('Sans file de réponses, l\'application ne doit pas démarrer.');
        } catch (InvalidConfigurationException $refusal) {
            self::assertStringContainsString('answer_queue', $refusal->getMessage());
        }
    }

    public function testTheDelegateToolNeedsAHelperAndListsTheHelpersOfTheApplication(): void
    {
        $this->kernel = new SynapseTestKernel(['common_tools' => ['delegate']]);

        try {
            $this->kernel->boot();
            self::fail('Sans aide, l\'application ne doit pas démarrer.');
        } catch (InvalidConfigurationException $refusal) {
            self::assertStringContainsString('doit en déclarer au moins un', $refusal->getMessage());
        }

        $this->kernel = new SynapseTestKernel(['common_tools' => ['delegate']], withChat: true);
        $this->kernel->boot();
        $tools = $this->service('test.assistant', Assistant::class);
        $toolbox = new \ReflectionProperty($tools, 'tools')->getValue($tools);
        \assert($toolbox instanceof ToolboxInterface);
        $delegate = array_values(array_filter($toolbox->getTools(), static fn (Tool $tool): bool => 'delegate' === $tool->getName()));

        self::assertCount(1, $delegate);
        self::assertStringContainsString('- lecteur : Lit une fiche', $delegate[0]->getDescription());
    }

    public function testABenchCaseWrittenWrongStopsTheBenchBeforeAnyCall(): void
    {
        foreach ([
            ['- nom: A', 'un cas a un nom, un usage, un message'],
            ["- nom: A\n  usage: inconnu\n  message: M\n  attendu: {dit: [x]}", '« usage » nomme un usage'],
            ["- nom: A\n  usage: chat\n  message: M\n  attendu: {contient: [x]}", '« attendu » ne connaît que'],
            ["- nom: A\n  usage: chat\n  message: M\n  sorte: x\n  attendu: {dit: [x]}", 'seulement les clés'],
        ] as [$yaml, $expected]) {
            try {
                BenchCommand::casesIn($yaml, TestPurpose::class);
                self::fail('Le cas mal écrit doit être refusé : '.$yaml);
            } catch (\UnexpectedValueException $refusal) {
                self::assertStringContainsString($expected, $refusal->getMessage());
            }
        }
    }

    public function testACommonToolAskedForWithoutWhatItNeedsStopsTheApplication(): void
    {
        foreach ([
            [['common_tools' => ['read_guide']], 'synapse.guides doit nommer leur dossier'],
            [['common_tools' => ['generate_image']], 'synapse.image_purpose doit le nommer'],
            [['common_tools' => ['find_free_slots']], 'find_free_slots demande un service'],
        ] as [$synapse, $expected]) {
            $this->kernel = new SynapseTestKernel($synapse);

            try {
                $this->kernel->boot();
                self::fail('L\'application ne doit pas démarrer.');
            } catch (InvalidConfigurationException $refusal) {
                self::assertStringContainsString($expected, $refusal->getMessage());
            }
        }
    }

    public function testARemoteMcpServerIsDeclaredWithItsRightAndItsPlacesAndAMalformedOneStopsTheApplication(): void
    {
        $budget = ['url' => 'https://budget.example/mcp', 'permission' => 'anyone', 'places' => ['assistant']];

        foreach ([
            [['mcp_clients' => ['Budget' => $budget]], 'un serveur se nomme en lettres minuscules'],
            [['mcp_clients' => ['budget' => ['url' => 'ftp://budget.example'] + $budget]], 'son adresse doit commencer par https://'],
            [['mcp_clients' => ['budget' => $budget, 'budget_maison' => ['prefix' => 'budget_m'] + $budget]], 'se confondent'],
            [['mcp_clients' => ['budget' => ['places' => ['mcp']] + $budget]], 'ne se redonnent pas au serveur MCP'],
            [['tool_places' => ['look_up' => ['assistant']], 'mcp_clients' => ['budget' => ['places' => []] + $budget]], 'n\'est placé nulle part'],
        ] as [$synapse, $expected]) {
            $this->kernel = new SynapseTestKernel($synapse);

            try {
                $this->kernel->boot();
                self::fail('L\'application ne doit pas démarrer.');
            } catch (InvalidConfigurationException $refusal) {
                self::assertStringContainsString($expected, $refusal->getMessage());
            }
        }

        $this->kernel = new SynapseTestKernel(['tool_places' => ['look_up' => ['assistant']], 'mcp_clients' => ['budget' => $budget]]);
        $this->kernel->boot();

        self::assertInstanceOf(RemoteMcpToolbox::class, $this->service('test.toolbox', ToolboxInterface::class));
        self::assertInstanceOf(RemoteTools::class, $this->kernel->getContainer()->get(RemoteTools::class));
        self::assertSame(['look_up', 'server:budget'], $this->service('test.tool_places', ToolPlaces::class)->in('assistant'));
    }

    public function testTheAnswerOfADeclaredServerIsBoundedAndTheApplicationSetsTheBound(): void
    {
        $budget = ['url' => 'https://budget.example/mcp', 'permission' => 'anyone'];
        $this->kernel = new SynapseTestKernel(['mcp_clients' => ['budget' => $budget, 'releves' => ['max_bytes' => 2_000_000] + $budget]]);
        $this->kernel->boot();

        $remote = $this->service('test.toolbox', ToolboxInterface::class);
        $servers = new \ReflectionProperty(RemoteMcpToolbox::class, 'servers')->getValue($remote);
        self::assertIsArray($servers);
        self::assertSame([10_000_000, 2_000_000], array_map(static fn (mixed $server): ?int => $server instanceof RemoteServer ? $server->most : null, $servers));
    }

    public function testARemoteMcpServerWhoseAddressComesFromTheEnvironmentStartsAndAnUnusableAddressLeavesItAbsent(): void
    {
        $_SERVER['SYNAPSE_TEST_BUDGET_URL'] = 'ftp://budget.example/mcp';

        try {
            $this->kernel = new SynapseTestKernel(['mcp_clients' => ['budget' => ['url' => '%env(SYNAPSE_TEST_BUDGET_URL)%', 'permission' => 'anyone']]]);
            $this->kernel->boot();

            $tools = $this->service('test.toolbox', ToolboxInterface::class)->getTools();

            self::assertSame([], array_values(array_filter(array_map(static fn ($tool): string => $tool->getName(), $tools), static fn (string $name): bool => str_starts_with($name, 'budget_'))), 'une adresse ni https ni http laisse le serveur absent, comme une panne');
        } finally {
            unset($_SERVER['SYNAPSE_TEST_BUDGET_URL']);
        }
    }

    public function testAStepOfAWorkIsMadeByTheServiceOfThePackageWithoutAnyTable(): void
    {
        $this->boot(new SynapseTestKernel(['tasks' => ['timezone' => 'Europe/Paris']]));
        $step = $this->kernel->getContainer()->get(WorkStep::class);
        self::assertInstanceOf(WorkStep::class, $step);

        $this->expectException(NoSettings::class);
        $step->take(new Work(TestPurpose::Chat, 'anne', 'Le colis', 'Regarder si le colis est arrivé.'));
    }

    public function testTheServersPeopleAddAreKeptInTheDatabaseSealedByTheApplicationAndOfferedWhereItPlacesThem(): void
    {
        $manager = $this->boot(new SynapseTestKernel(
            ['tool_places' => ['look_up' => ['assistant', 'mcp']], 'added_servers' => ['enabled' => true, 'permission' => 'anyone', 'places' => ['assistant'], 'internal' => ['https://10.0.0.9'], 'http_client' => 'app.http']],
            services: [SecretSeal::class => PlainSeal::class, 'app.http' => FakeServiceClient::class],
        ));
        $connections = $this->kernel->getContainer()->get(ServerConnections::class);
        self::assertInstanceOf(ServerConnections::class, $connections);
        $http = $this->kernel->getContainer()->get('app.http');
        self::assertInstanceOf(FakeServiceClient::class, $http);
        $http->service->keys = ['Authorization: Bearer cle'];

        $added = $connections->add('anne', 'Maison', 'https://10.0.0.9/mcp');
        $manager->getConnection()->executeStatement("UPDATE synapse_added_server SET address = 'https://10.0.0.9/s/cl3-du-chemin/mcp'");
        self::assertTrue($connections->useKey('anne', $added->id, 'cle')->works());

        $row = $manager->getConnection()->fetchAssociative('SELECT * FROM synapse_added_server');
        self::assertIsArray($row);
        self::assertSame('https://10.0.0.9', $row['address'], 'une ligne qui se réécrit perd le chemin qu\'elle gardait en clair');
        self::assertStringStartsWith('sceau-de-l-appli:', (string) $row['sealed']);
        self::assertStringNotContainsString('cle"', implode('', array_map(strval(...), $row)));
        self::assertSame(AddedServerState::Connected, $connections->of('anne')[0]->state);
        self::assertSame([], $connections->of('paul'));
        self::assertFalse($connections->remove('anne', 'pas-un-identifiant'));

        self::assertSame(['look_up', 'server:added-by-person'], $this->service('test.tool_places', ToolPlaces::class)->in('assistant'));
        $tools = static fn (array $choosable): array => array_map(static fn (ChoosableTool $tool): string => $tool->tool, $choosable);
        $consents = $this->service('test.tool_consents', ToolConsents::class);
        self::assertContains('own_maison_switch_light', $tools($consents->choosable('anne')), 'la personne les règle un par un');
        self::assertNotContains('own_maison_switch_light', $tools($consents->choosable('paul')));

        $consents->set('anne', 'own_maison_switch_light', ToolConsent::Always);
        self::assertTrue($connections->remove('anne', $added->id));
        self::assertSame([], $consents->of('anne'));
        self::assertSame(0, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM synapse_added_server'));
    }

    public function testAddedServersStayOffUntilTheApplicationOpensThemAndSaysWhoMayUseThem(): void
    {
        $this->boot();
        self::assertFalse($this->kernel->getContainer()->has(ServerConnections::class));
        $this->kernel->shutdown();

        foreach ([
            [['added_servers' => ['enabled' => true]], 'le droit que leurs outils demandent n\'est pas dit'],
            [['added_servers' => ['permission' => 'anyone', 'places' => ['mcp']]], 'ne se redonnent pas au serveur MCP'],
            [['tool_places' => ['look_up' => ['assistant']], 'added_servers' => ['permission' => 'anyone']], 'placés nulle part'],
            [['added_servers' => ['permission' => 'anyone'], 'mcp_clients' => ['own_budget' => ['url' => 'https://budget.example/mcp', 'permission' => 'anyone']]], 'se confond avec le leur'],
        ] as [$synapse, $expected]) {
            $this->kernel = new SynapseTestKernel($synapse);

            try {
                $this->kernel->boot();
                self::fail('L\'application ne doit pas démarrer.');
            } catch (InvalidConfigurationException $refusal) {
                self::assertStringContainsString($expected, $refusal->getMessage());
            }
        }
    }

    public function testEveryToolIsPlacedSomewhereAndEveryPlacedNameIsATool(): void
    {
        foreach ([
            [['common_tools' => ['report_missing'], 'tool_places' => ['look_up' => ['assistant']]], 'L\'outil report_missing n\'est placé nulle part'],
            [['tool_places' => ['look_up' => ['assistant'], 'lookup' => ['assistant']]], '« lookup » est placé, mais aucun outil ne porte ce nom'],
        ] as [$synapse, $expected]) {
            $this->kernel = new SynapseTestKernel($synapse);

            try {
                $this->kernel->boot();
                self::fail('L\'application ne doit pas démarrer.');
            } catch (InvalidConfigurationException $refusal) {
                self::assertStringContainsString($expected, $refusal->getMessage());
            }
        }

        $this->kernel = new SynapseTestKernel(['common_tools' => ['report_missing'], 'tool_places' => ['look_up' => ['assistant', 'mcp'], 'report_missing' => ['assistant']]]);
        $this->kernel->boot();
        $places = $this->service('test.tool_places', ToolPlaces::class);

        self::assertSame(['look_up', 'report_missing'], $places->in('assistant'));
        self::assertSame(['look_up'], $places->in(ToolPlaces::MCP));
        self::assertSame([], $places->in('lecture_mails'), 'un endroit sans outil n\'en propose aucun');
    }

    public function testWithoutPlacementEveryToolIsOfferedEverywhere(): void
    {
        $this->kernel = new SynapseTestKernel();
        $this->kernel->boot();

        self::assertNull($this->service('test.tool_places', ToolPlaces::class)->in('assistant'));
    }

    public function testThePurposeThatDrawsMustAskForTheImageRole(): void
    {
        $this->kernel = new SynapseTestKernel(['image_purpose' => 'chat']);

        try {
            $this->kernel->boot();
            self::fail('L\'application ne doit pas démarrer.');
        } catch (InvalidConfigurationException $refusal) {
            self::assertStringContainsString('doit demander le rôle « image »', $refusal->getMessage());
        }
    }

    public function testThePurposeThatSpeaksMustAskForTheVoiceRole(): void
    {
        $this->kernel = new SynapseTestKernel(['speech_purpose' => 'chat']);

        try {
            $this->kernel->boot();
            self::fail('L\'application ne doit pas démarrer.');
        } catch (InvalidConfigurationException $refusal) {
            self::assertStringContainsString('doit demander le rôle « voice »', $refusal->getMessage());
        }
    }

    public function testAnApplicationWhosePurposesAreNotTextValuesDoesNotStart(): void
    {
        $this->kernel = new SynapseTestKernel(['purposes' => IntPurpose::class]);

        try {
            $this->kernel->boot();
            self::fail('L\'application ne doit pas démarrer.');
        } catch (InvalidConfigurationException $refusal) {
            self::assertStringContainsString('doit avoir une valeur en texte', $refusal->getMessage());
        }
    }

    public function testAnApplicationThatDeclaresAMissingPlatformDoesNotStart(): void
    {
        $this->kernel = new SynapseTestKernel(withPlatform: false);

        try {
            $this->kernel->boot();
            self::fail('L\'application ne doit pas démarrer.');
        } catch (LogicException $refusal) {
            self::assertStringContainsString('test.platform', $refusal->getMessage());
        }
    }

    /**
     * @param list<ContentInterface> $parts
     */
    private function storedThread(Conversations $kept, array $parts): string
    {
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');
        $id = Uuid::v7()->toRfc4122();
        $kept->add(new Conversation($id, 'compte-1', null, 'chat', 'Pièces', $now, $now));
        $encoded = MessageCodec::encode(Message::ofUser(...$parts));
        \assert(null !== $encoded);
        $kept->replaceFrom($id, 0, [new ConversationMessage(Uuid::v7()->toRfc4122(), $id, 0, $encoded[0], $encoded[1], $now)]);

        return $id;
    }

    public function testForgettingANoteThroughThePackageClosesItsFactInTheTableWithoutErasingIt(): void
    {
        $connection = $this->boot(new SynapseTestKernel(['common_tools' => ['remember']]))->getConnection();
        $memories = $this->service('test.fact_memories', FactMemories::class);
        $id = Uuid::v7()->toRfc4122();

        $memories->add(new Memory($id, MemoryScope::Person, 'anne', null, 'Préfère le tutoiement.', MemoryOrigin::Typed, 'anne', new \DateTimeImmutable('2026-12-01 10:00')));
        self::assertTrue($memories->forget($id, 'anne'));

        $row = $connection->fetchAssociative('SELECT statement, origin, status, evidence, closed_at, closed_why FROM synapse_fact WHERE id = ?', [$id]);
        self::assertIsArray($row);
        self::assertSame('Préfère le tutoiement.', $row['statement']);
        self::assertSame('human', $row['origin']);
        self::assertNotNull($row['closed_at']);
        self::assertSame(FactMemories::FORGOTTEN, $row['closed_why']);
        self::assertSame([['kind' => 'said', 'text' => 'Préfère le tutoiement.']], json_decode((string) $row['evidence'], true));
        self::assertSame([], $memories->of('anne'));
    }

    public function testTheOldNotesAreTakenIntoTheFactsUnderTheirIdsAndTakingThemAgainDoesNothing(): void
    {
        $connection = $this->boot(new SynapseTestKernel(['common_tools' => ['remember']]))->getConnection();
        $kept = '0193f1a0-0000-7000-8000-00000000AAAA';
        $connection->insert('synapse_memory', ['id' => $kept, 'scope' => 'person', 'account' => 'anne', 'subject' => null, 'text' => 'Signe « A. ».', 'origin' => 'typed', 'author' => 'anne', 'at' => new \DateTimeImmutable('2026-12-01 10:00')], ['at' => Types::DATETIME_IMMUTABLE]);
        $connection->insert('synapse_memory', ['id' => 'note-ancienne', 'scope' => 'subject', 'account' => null, 'subject' => 'dossier-7', 'text' => 'Le client ne répond que le matin.', 'origin' => 'accepted', 'author' => 'anne', 'at' => new \DateTimeImmutable('2026-12-02 10:00')], ['at' => Types::DATETIME_IMMUTABLE]);

        $first = $this->command('synapse:memories:to-facts');
        self::assertSame(Command::SUCCESS, $first->execute([]));
        self::assertStringContainsString('2 note(s) reprise(s), 0 déjà reprise(s)', $first->getDisplay());

        $facts = $this->service('test.facts', Facts::class);
        $fact = $facts->get(strtolower($kept));
        self::assertNotNull($fact, 'une note se reprend sous son identifiant');
        self::assertSame(FactOrigin::Person, $fact->origin);
        self::assertSame('2026-12-01 10:00', $fact->createdAt->format('Y-m-d H:i'));
        self::assertSame(['Le client ne répond que le matin.'], array_map(static fn (Memory $memory): string => $memory->text, $this->service('test.fact_memories', FactMemories::class)->recall(null, 'dossier-7')));
        self::assertSame(MemoryOrigin::Accepted, $this->service('test.fact_memories', FactMemories::class)->recall(null, 'dossier-7')[0]->origin);

        $again = $this->command('synapse:memories:to-facts');
        self::assertSame(Command::SUCCESS, $again->execute([]));
        self::assertStringContainsString('0 note(s) reprise(s), 2 déjà reprise(s)', $again->getDisplay());
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM synapse_memory'), 'l\'ancienne table n\'est pas vidée');
    }

    public function testTheMemoryIsWiredFromTheConfigurationAndSearchedThroughThePackage(): void
    {
        $this->boot(new SynapseTestKernel([
            'purposes' => EmbeddingPurpose::class,
            'common_tools' => ['search_memory'],
            'facts' => ['evidence_kinds' => ['note' => ['rank' => 'life', 'source' => true, 'label' => 'Une note']], 'revision' => ['retained' => 2]],
            'memory' => ['purpose' => 'memory', 'text_search' => 'french', 'dimensions' => 768, 'favoured' => 'fact', 'search_share' => 0.25],
        ]));

        self::assertInstanceOf(PostgresMemoryChunks::class, $this->service('test.memory_chunks', MemoryChunks::class));
        self::assertSame(['look_up', 'search_memory'], self::toolNames($this->service('test.toolbox', ToolboxInterface::class)));

        $search = $this->service('test.memory_search', MemorySearch::class);
        self::assertSame(['fact'], $search->allowed(null), 'sans sources de l\'application, les faits du paquet seuls');
        self::assertSame(768, new \ReflectionProperty($search, 'dimensions')->getValue($search));
        $embeddings = new \ReflectionProperty($search, 'embeddings')->getValue($search);
        self::assertInstanceOf(GatewayMemoryEmbeddings::class, $embeddings, 'sans service de l\'application, les empreintes passent par la porte');
        self::assertSame(EmbeddingPurpose::Memory, new \ReflectionProperty($embeddings, 'purpose')->getValue($embeddings));
        self::assertSame(768, new \ReflectionProperty($embeddings, 'dimensions')->getValue($embeddings));
        self::assertSame(0.25, new \ReflectionProperty($embeddings, 'searchShare')->getValue($embeddings));
        self::assertNotNull(new \ReflectionProperty($embeddings, 'ceilings')->getValue($embeddings), 'la part des recherches se garde sur les plafonds du paquet');
        $index = $this->service('test.memory_index', MemoryIndex::class);
        self::assertSame($embeddings, new \ReflectionProperty($index, 'embeddings')->getValue($index), 'le rangement et la recherche ont les mêmes empreintes');

        $revision = $this->service('test.fact_revision', FactRevision::class);
        $bounds = new \ReflectionProperty($revision, 'bounds')->getValue($revision);
        self::assertInstanceOf(RevisionBounds::class, $bounds);
        self::assertSame(2, $bounds->retained);
        $kinds = new \ReflectionProperty($revision, 'kinds')->getValue($revision);
        self::assertInstanceOf(EvidenceKinds::class, $kinds);
        self::assertSame(Reliability::Life, $kinds->find('note')?->rank);
    }

    public function testTheMemoryTakesTheEmbeddingsOfTheApplicationAndItsTestsReplaceThemWithTheDouble(): void
    {
        $this->boot(new SynapseTestKernel(
            ['memory' => ['embeddings' => 'app.embeddings', 'chunks' => 'app.chunks', 'dimensions' => 3072]],
            services: ['app.embeddings' => ScriptedMemoryEmbeddings::class, 'app.chunks' => InMemoryMemoryChunks::class],
        ));
        $double = $this->service('app.embeddings', ScriptedMemoryEmbeddings::class);
        $search = $this->service('test.memory_search', MemorySearch::class);

        self::assertSame($double, new \ReflectionProperty($search, 'embeddings')->getValue($search), 'le service nommé par synapse.memory.embeddings calcule les empreintes, sans usage');
        $index = $this->service('test.memory_index', MemoryIndex::class);
        $index->refresh('anne', [new MemoryChunk('note', 'n-1', 0, new \DateTimeImmutable('2026-12-10 09:00'), 'Garage', 'Vidange jeudi.')]);
        self::assertSame([], $search->search('anne', 'vidange'), 'les morceaux d\'une note ne se montrent que par les sources de l\'application');
        self::assertSame(["Garage\nVidange jeudi.", 'vidange'], $double->sent);
        $this->kernel->shutdown();

        // Comme dans le services_test.yaml d'une application dont la mémoire passe par la porte.
        $this->boot(new SynapseTestKernel(
            ['purposes' => EmbeddingPurpose::class, 'memory' => ['purpose' => 'memory', 'chunks' => 'app.chunks']],
            services: [ScriptedMemoryEmbeddings::class => ScriptedMemoryEmbeddings::class, 'app.chunks' => InMemoryMemoryChunks::class],
            aliases: [MemoryEmbeddings::class => ScriptedMemoryEmbeddings::class],
        ));
        $search = $this->service('test.memory_search', MemorySearch::class);
        self::assertSame($this->service(ScriptedMemoryEmbeddings::class, ScriptedMemoryEmbeddings::class), new \ReflectionProperty($search, 'embeddings')->getValue($search), 'l\'alias MemoryEmbeddings se remplace dans les tests de l\'application');
        $this->kernel->shutdown();

        $this->boot(new SynapseTestKernel(['memory' => ['chunks' => 'app.chunks']], services: ['app.chunks' => InMemoryMemoryChunks::class]));
        $search = $this->service('test.memory_search', MemorySearch::class);
        self::assertNull(new \ReflectionProperty($search, 'embeddings')->getValue($search), 'ni usage ni service : par les mots seuls');
        $this->kernel->shutdown();

        $this->kernel = new SynapseTestKernel(['memory' => ['embeddings' => 'app.absent']]);

        try {
            $this->kernel->boot();
            self::fail('un service d\'empreintes qui n\'existe pas ne doit pas laisser démarrer');
        } catch (ServiceNotFoundException $refusal) {
            self::assertStringContainsString('app.absent', $refusal->getMessage());
        }
    }

    public function testTheMemoryRefusesToStartWhenItIsDeclaredWrong(): void
    {
        foreach ([
            [['purposes' => EmbeddingPurpose::class, 'memory' => ['purpose' => 'sorting']], 'doit demander le rôle « embedding »'],
            [['memory' => ['table' => 'memory; DROP TABLE x']], 'lettres minuscules'],
            [['memory' => ['search_share' => 1.5]], 'synapse.memory.search_share est la part des plafonds du jour gardée aux recherches, entre 0 et 1'],
            [['memory' => ['search_share' => -0.1]], 'entre 0 et 1'],
            [['facts' => ['evidence_kinds' => ['web' => ['rank' => 'life']]]], 'web'],
            [['memory' => ['timezone' => 'Lune/Mer']], 'mal déclarée'],
        ] as [$config, $expected]) {
            $this->kernel = new SynapseTestKernel($config);

            try {
                $this->kernel->boot();
                self::fail('la mémoire mal déclarée ne doit pas démarrer');
            } catch (InvalidConfigurationException $refusal) {
                self::assertStringContainsString($expected, $refusal->getMessage());
            }
        }
    }

    public function testAnApplicationHasTheInstructionsOfClaudeKeptWithoutWiringAnything(): void
    {
        $this->boot();
        $event = new InvocationEvent(new Claude('claude-test'), new MessageBag(Message::forSystem('Tu es un assistant.'), Message::ofUser('Bonjour')), ['cache_control' => ['type' => 'ephemeral']]);
        $this->service('event_dispatcher', EventDispatcherInterface::class)->dispatch($event);

        self::assertSame([['type' => 'text', 'text' => 'Tu es un assistant.', 'cache_control' => ['type' => 'ephemeral']]], $event->getOptions()['system'] ?? null);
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
     * @return list<string>
     */
    private static function toolNames(ToolboxInterface $toolbox): array
    {
        $names = array_map(static fn (Tool $tool): string => $tool->getName(), $toolbox->getTools());
        sort($names);

        return $names;
    }

    private function gateway(): Gateway
    {
        return $this->service('test.gateway', Gateway::class);
    }

    private function editor(): SettingsEditor
    {
        return $this->service('test.editor', SettingsEditor::class);
    }

    private function command(string $name): CommandTester
    {
        \assert(null !== $this->kernel);

        return new CommandTester(new Application($this->kernel)->find($name));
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
