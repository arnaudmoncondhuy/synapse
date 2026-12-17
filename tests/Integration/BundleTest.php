<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\MissingReports;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\SettingsRejected;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\DrawingPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\IntPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;

final class BundleTest extends TestCase
{
    private ?SynapseTestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        new Filesystem()->remove(sys_get_temp_dir().'/synapse-test');
    }

    public function testTheTablesAreDescribedToDoctrineAndPassItsValidation(): void
    {
        $manager = $this->boot();

        self::assertSame('synapse_model_call', $manager->getClassMetadata(CallRecord::class)->getTableName());
        self::assertSame('synapse_settings_version', $manager->getClassMetadata(SettingsVersion::class)->getTableName());
        self::assertSame([], new SchemaValidator($manager)->validateMapping());
        self::assertTrue(new SchemaValidator($manager)->schemaInSyncWithMetadata());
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
            self::assertStringContainsString('« research » demande le rôle « strong »', implode("\n", $refusal->faults));
        }

        self::assertSame($kept->id, $this->service('test.settings_store', SettingsStore::class)->current()?->id);
    }

    public function testSettingsGoOutAndComeBackThroughTheConsole(): void
    {
        $this->boot();
        $file = sys_get_temp_dir().'/synapse-test/settings.json';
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
        self::assertStringContainsString('demande le rôle', $import->getDisplay());
    }

    public function testTheAssistantAnswersWithTheApplicationsToolsAndThePackagesOnes(): void
    {
        $this->boot();
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');

        $answer = $this->service('test.assistant', Assistant::class)->answer(TestPurpose::Chat, new MessageBag(Message::ofUser('Bonjour')));

        self::assertSame(Ending::Answered, $answer->ending);
        self::assertSame('Bonjour', $answer->text());
        self::assertSame(['ask_person', 'look_up', 'report_missing'], self::toolNames($this->service('test.toolbox', ToolboxInterface::class)));
    }

    public function testAThreadAndItsMessagesAreKeptInTheDatabase(): void
    {
        $this->boot();
        $this->service('test.editor', SettingsEditor::class)->save(SynapseTestKernel::settings(), 'arnaud');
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
        $this->boot();

        $this->service('test.toolbox', ToolboxInterface::class)->execute(new ToolCall('c1', 'report_missing', ['missing' => 'Un outil pour lire les factures.']));

        $reports = $this->service('test.missing_reports', MissingReports::class)->latest();
        self::assertCount(1, $reports);
        self::assertSame('Un outil pour lire les factures.', $reports[0]->text);
    }

    public function testThePackageReadsTheTimeOnTheApplicationsClock(): void
    {
        $this->boot(new SynapseTestKernel(withClock: true));

        $this->service('test.toolbox', ToolboxInterface::class)->execute(new ToolCall('c1', 'report_missing', ['missing' => 'Un outil pour lire les factures.']));

        $reports = $this->service('test.missing_reports', MissingReports::class)->latest();
        self::assertSame('2026-03-04 10:00:00', $reports[0]->reportedAt->format('Y-m-d H:i:s'));
    }

    public function testACommonToolAppearsOnlyWhenTheApplicationGivesItWhatItNeeds(): void
    {
        $this->kernel = new SynapseTestKernel(['purposes' => DrawingPurpose::class, 'image_purpose' => 'drawing', 'guides' => __DIR__], withBackends: true);
        $this->kernel->boot();

        self::assertSame(['ask_person', 'find_free_slots', 'generate_image', 'look_up', 'read_guide', 'report_missing'], self::toolNames($this->service('test.toolbox', ToolboxInterface::class)));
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
