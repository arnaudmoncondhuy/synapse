<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Bridge\Console\Wiring;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineCallTraces;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineConversations;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineHeldAnswerStore;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\RegistrationController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ApiController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\MemoryController;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallTrace;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\HeldAnswer;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryConversations;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMemories;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMemoryChunks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\AccountCipher;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FakeBrowser;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FakeSandbox;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\StoredKeys;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPrompts;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestTaskRunner;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestTwoStageWake;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestWake;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Ce que `synapse:doctor` dit du branchement, et ce que les pages de suivi répondent quand il est
 * incomplet.
 */
final class WiringTest extends TestCase
{
    private const string CREATE = 'bin/console doctrine:migrations:diff, puis bin/console doctrine:migrations:migrate.';

    private ?SynapseTestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        new Filesystem()->remove(SynapseTestKernel::folder());
    }

    public function testTheDoctorNamesTheMissingTablesAndHowToCreateThemInsteadOfAnSqlError(): void
    {
        $this->kernel = new SynapseTestKernel();
        $this->kernel->boot();

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('Le branchement du paquet ne suffit pas', $said);
        self::assertStringContainsString('synapse_settings_version, synapse_model_call', $said);
        self::assertStringContainsString(self::CREATE, $said);
        self::assertStringNotContainsString('SQLSTATE', $said);
        self::assertStringNotContainsString('Les réglages permettent', $said);
    }

    public function testTheDoctorSaysWhatIsMissingBeforeWhatIsOnlyGoodToKnow(): void
    {
        $this->start(new SynapseTestKernel(), without: ['synapse_model_call', 'synapse_burst', 'synapse_question']);

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertMatchesRegularExpression('/absentes de la base : synapse_model_call\..*À savoir : 2 autres tables du paquet/s', $said);
        self::assertStringNotContainsString('synapse_burst', $said, 'la même migration les crée : leur nombre suffit');
    }

    public function testTheDoctorSaysHowToImportTheFirstSettings(): void
    {
        $this->kernel = new SynapseTestKernel();
        $this->kernel->boot();
        $manager = $this->manager();
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('en importer avec la commande synapse:settings:import', $said);
    }

    public function testTheDoctorFailsWhenTheTableOfTheCallsIsMissingEvenIfTheSettingsAreRight(): void
    {
        $this->start(new SynapseTestKernel(), without: ['synapse_model_call']);

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('absentes de la base : synapse_model_call. Les créer : '.self::CREATE, $said);
        self::assertStringContainsString('Les réglages permettent à chaque usage de partir', $said);
    }

    public function testTheDoctorTriesNoModelWhileSomethingIsMissing(): void
    {
        $this->start(new SynapseTestKernel(), without: ['synapse_model_call']);

        [$code, $said] = $this->doctor(['--live' => true]);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringNotContainsString('répond', $said);
    }

    public function testTheDoctorOnlyMentionsATableThatServesNoneOfWhatIsWired(): void
    {
        $this->start(new SynapseTestKernel(), without: ['synapse_burst', 'synapse_question']);

        [$code, $said] = $this->doctor();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('À savoir : des tables du paquet, utiles seulement à une application qui s\'en sert, sont absentes de la base : synapse_burst, synapse_question.', $said);
    }

    public function testAnApplicationThatOnlyAsksQuestionsMayDoWithoutTheTablesOfTheRest(): void
    {
        $unread = ['synapse_call_trace', 'synapse_gesture', 'synapse_feature_choice', 'synapse_tool_choice', 'synapse_conversation', 'synapse_conversation_message', 'synapse_conversation_attachment', 'synapse_fact', 'synapse_initiative', 'synapse_scheduled_task', 'synapse_task_pass', 'synapse_missing_report', 'synapse_mcp_call'];
        $this->start(new SynapseTestKernel(['traces' => ['enabled' => false]]), without: $unread);

        [$code, $said] = $this->doctor();

        self::assertSame(Command::SUCCESS, $code);

        foreach ($unread as $table) {
            self::assertMatchesRegularExpression('/À savoir : des tables[^\n]*\b'.$table.'\b/', $said);
        }
    }

    #[TestWith(['synapse_scheduled_task'])]
    #[TestWith(['synapse_missing_report'])]
    #[TestWith(['synapse_mcp_call'])]
    #[TestWith(['synapse_conversation'])]
    #[TestWith(['synapse_gesture'])]
    #[TestWith(['synapse_initiative'])]
    public function testTheDoctorAsksForTheTablesThatThePagesAndTheChatRead(string $table): void
    {
        $this->start(new SynapseTestKernel(['admin' => ['role' => null]], withChat: true), without: [$table]);

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('absentes de la base : '.$table.'.', $said);
    }

    /**
     * @param array<string, mixed> $synapse
     */
    #[TestWith([['common_tools' => ['leave_question']], 'synapse_question'])]
    #[TestWith([['common_tools' => ['remember']], 'synapse_fact'])]
    #[TestWith([['common_tools' => ['schedule_task']], 'synapse_scheduled_task'])]
    #[TestWith([['common_tools' => ['schedule_task']], 'synapse_tool_choice'])]
    #[TestWith([['mcp_server' => true], 'synapse_gesture'])]
    #[TestWith([['common_tools' => ['report_missing']], 'synapse_missing_report'])]
    #[TestWith([['traces' => ['enabled' => true]], 'synapse_call_trace'])]
    #[TestWith([['mcp_server' => true], 'synapse_mcp_agent_address'])]
    public function testTheDoctorAsksForATableOnceTheConfigurationUsesIt(array $synapse, string $table): void
    {
        $this->start(new SynapseTestKernel($synapse), without: [$table]);

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('absentes de la base : '.$table.'.', $said);
    }

    /**
     * @param class-string $service
     */
    #[TestWith([TestWake::class, 'synapse_initiative'])]
    #[TestWith([TestWake::class, 'synapse_tool_choice'])]
    #[TestWith([TestTwoStageWake::class, 'synapse_kept_word'])]
    #[TestWith([TestTaskRunner::class, 'synapse_scheduled_task'])]
    #[TestWith([TestTaskRunner::class, 'synapse_task_pass'])]
    #[TestWith([TestPrompts::class, 'synapse_prompt_version'])]
    public function testTheDoctorAsksForTheTablesOfTheWakesTheTasksAndTheConsignesTheApplicationDeclares(string $service, string $table): void
    {
        $this->start(new SynapseTestKernel(withTasks: true, services: [$service => $service]), without: [$table]);

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('absentes de la base : '.$table.'.', $said);
    }

    public function testNotesTheApplicationKeepsItselfDoNotAskForTheTableOfTheFacts(): void
    {
        $this->start(new SynapseTestKernel(['common_tools' => ['remember'], 'memories' => 'app.memories'], services: ['app.memories' => InMemoryMemories::class]), without: ['synapse_fact']);

        self::assertSame(Command::SUCCESS, $this->doctor()[0]);
    }

    /**
     * @param array<string, mixed>        $synapse
     * @param array<string, class-string> $services
     */
    #[DataProvider('replacedStores')]
    public function testTheDoctorAsksForNoTableOfAStoreTheApplicationReplaces(array $synapse, array $services): void
    {
        $this->start(new SynapseTestKernel($synapse, services: $services), without: ['synapse_model_call']);

        self::assertSame([Command::SUCCESS, "Les réglages permettent à chaque usage de partir et d'être compté.\n"], $this->doctor());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, class-string>}>
     */
    public static function replacedStores(): iterable
    {
        yield 'par la configuration' => [['call_log' => 'app.call_log'], ['app.call_log' => InMemoryCallLog::class]];
        yield 'par un service de même nom' => [[], [CallLog::class => InMemoryCallLog::class]];
    }

    public function testTheDoctorAsksForTheChunksOfTheMemoryOnlyWhenTheMemoryIsSearchedInThePackagesTable(): void
    {
        $this->start(new SynapseTestKernel(['common_tools' => ['search_memory']]));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('synapse_memory_chunk, est absente de la base, et Doctrine ne la crée pas', $said);

        $this->kernel->shutdown();
        $this->start(new SynapseTestKernel(['common_tools' => ['search_memory'], 'memory' => ['chunks' => 'app.chunks']], services: ['app.chunks' => InMemoryMemoryChunks::class]));

        self::assertSame(Command::SUCCESS, $this->doctor()[0]);
    }

    public function testTheDoctorFindsATableTheApplicationHidesFromItsMigrations(): void
    {
        $this->start(new SynapseTestKernel());
        $this->connection()->getConfiguration()->setSchemaAssetsFilter(static fn (): bool => false);

        self::assertSame(Command::SUCCESS, $this->doctor()[0]);
    }

    public function testTheDoctorSaysInOneSentenceThatTheDatabaseCannotBeRead(): void
    {
        $this->kernel = new SynapseTestKernel(database: 'sqlite:////dossier/absent/base.sqlite');
        $this->kernel->boot();

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('La base de données ne se lit pas ; vérifier DATABASE_URL', $said);
    }

    public function testTheDoctorSaysThatTheCipherOfTheConversationsDoesNotWorkAndWhatStaysInClear(): void
    {
        $this->start(new SynapseTestKernel(['conversation_cipher' => 'app.cipher', 'traces' => ['enabled' => true], 'common_tools' => ['remember']], services: ['app.cipher' => AccountCipher::class]));
        $now = new \DateTimeImmutable();
        new DoctrineConversations($this->connection())->add(new Conversation('0193f3a4-0000-7000-8000-000000000001', 'anne', null, 'chat', 'Mon vélo', $now, $now));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('garde du texte en clair : les traces des appels (synapse.traces.enabled: false les coupe, puis bin/console synapse:traces:purge --all les efface), les notes et les faits retenus.', $said);
        self::assertStringContainsString('bin/console synapse:conversations:encrypt', $said, 'une conversation d\'avant reste à chiffrer');

        $encrypt = new CommandTester(new Application($this->kernel)->find('synapse:conversations:encrypt'));
        self::assertSame(Command::SUCCESS, $encrypt->execute([]));
        self::assertStringContainsString('1 conversation(s) chiffrée(s).', $encrypt->getDisplay(true));
        self::assertStringNotContainsString('synapse:conversations:encrypt', $this->doctor()[1]);

        AccountCipher::$root = '';

        try {
            [$code, $said] = $this->doctor();
        } finally {
            AccountCipher::$root = AccountCipher::ROOT;
        }

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('Le chiffreur des conversations (synapse.conversation_cipher) ne marche pas', $said);
    }

    public function testTheDoctorNamesTheTracesAndTheHeldAnswersKeptInClearBeforeTheCipher(): void
    {
        $this->start(new SynapseTestKernel(['conversation_cipher' => 'app.cipher', 'traces' => ['enabled' => false]], services: ['app.cipher' => AccountCipher::class]));
        self::assertStringNotContainsString('À savoir', $this->doctor()[1]);
        $now = new \DateTimeImmutable();
        new DoctrineCallTraces($this->connection())->record(new CallTrace('0193f3a4-0000-7000-8000-000000000001', $now, null, [['role' => 'user', 'text' => 'Mon vélo grince', 'files' => 0, 'tool' => null]], [], null, [], null, null, null));
        new DoctrineHeldAnswerStore($this->connection())->hold(new HeldAnswer('devis:1', 'anne', 'chat', ['geste' => 'Envoyer'], $now, $now->modify('+1 day')));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('bin/console synapse:traces:purge --all', $said);
        self::assertStringContainsString('bin/console synapse:conversations:encrypt', $said);

        $console = new Application($this->kernel);
        $encrypt = new CommandTester($console->find('synapse:conversations:encrypt'));
        $encrypt->execute([]);
        self::assertStringContainsString('1 réponse(s) gardée(s)', $encrypt->getDisplay(true));
        new CommandTester($console->find('synapse:traces:purge'))->execute(['--all' => true]);
        self::assertStringNotContainsString('À savoir', $this->doctor()[1]);
    }

    public function testACipherThatTheConversationsDoNotUseIsRefusedOrNamedByTheDoctor(): void
    {
        $this->start(new SynapseTestKernel(['conversation_cipher' => 'app.cipher'], services: ['app.cipher' => AccountCipher::class, Conversations::class => InMemoryConversations::class]));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('qui ne dit pas les chiffrer', $said);
        $this->kernel->shutdown();

        try {
            new SynapseTestKernel(['conversation_cipher' => 'app.cipher', 'conversations' => 'app.conversations'], services: ['app.cipher' => AccountCipher::class, 'app.conversations' => InMemoryConversations::class])->boot();
            self::fail('Un rangement de l\'application chiffre lui-même.');
        } catch (InvalidConfigurationException $refused) {
            self::assertStringContainsString('synapse.conversation_cipher ne chiffre que les tables du paquet', $refused->getMessage());
        }
    }

    public function testTheDoctorSaysThatAKeyTheApplicationGivesIsMissingAndFailsOnlyWhenAModelNeedsIt(): void
    {
        StoredKeys::hold([]);
        $this->start(new SynapseTestKernel(['ovh' => ['keys' => 'app.keys']], services: ['app.keys' => StoredKeys::class]));

        [$code, $said] = $this->doctor();
        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('À savoir : La clé de « synapse.platform.ovh » manque', $said);

        $settings = SynapseTestKernel::settings();
        $settings['models']['spare'] = ['platform' => 'synapse.platform.ovh', 'family' => 'openai', 'region' => 'eu'] + $settings['models']['scripted-light'];
        $settings['roles']['standard']['fallbacks'] = ['spare'];
        $editor = $this->kernel->getContainer()->get('test.editor');
        \assert($editor instanceof SettingsEditor);
        $editor->save($settings, 'compte-7');

        [$code, $said] = $this->doctor(['--live' => true]);
        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('  - La clé de « synapse.platform.ovh » manque', $said);

        StoredKeys::hold(['synapse.platform.ovh' => 'cle-tres-reconnaissable'], broken: true);
        [$code, $said] = $this->doctor();
        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('n\'a pas pu être lue (DomainException)', $said);
        self::assertStringNotContainsString('cle-tres-reconnaissable', $said);

        StoredKeys::hold(['synapse.platform.ovh' => 'cle-tres-reconnaissable']);
        self::assertSame([Command::SUCCESS, "Les réglages permettent à chaque usage de partir et d'être compté.\n"], $this->doctor());
    }

    /**
     * @param array<string, mixed> $synapse
     */
    #[TestWith([['ovh' => ['api_key' => '%env(SYNAPSE_TEST_KEY)%']], 'synapse.platform.ovh', 'synapse.ovh.api_key'])]
    #[TestWith([['vertex' => ['project_id' => '%env(SYNAPSE_TEST_KEY)%']], 'synapse.platform.vertexai', 'synapse.vertex.project_id'])]
    public function testTheDoctorSaysThatAValueOfTheConfigurationIsAbsentOrEmptyAndFailsOnlyWhenAModelNeedsIt(array $synapse, string $platform, string $setting): void
    {
        unset($_SERVER['SYNAPSE_TEST_KEY'], $_ENV['SYNAPSE_TEST_KEY']);
        $this->start(new SynapseTestKernel($synapse));

        [$code, $said] = $this->doctor();
        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('À savoir : Il manque à « '.$platform.' » la variable d\'environnement SYNAPSE_TEST_KEY.', $said);

        $settings = SynapseTestKernel::settings();
        $settings['models']['spare'] = ['platform' => $platform, 'family' => 'gemini', 'region' => 'eu'] + $settings['models']['scripted-light'];
        $settings['roles']['standard']['fallbacks'] = ['spare'];
        $editor = $this->kernel->getContainer()->get('test.editor');
        \assert($editor instanceof SettingsEditor);
        $editor->save($settings, 'compte-7');

        [$code, $said] = $this->doctor();
        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('SYNAPSE_TEST_KEY', $said);

        try {
            foreach (['' => Command::FAILURE, 'valeur-reconnaissable' => Command::SUCCESS] as $value => $expected) {
                $_SERVER['SYNAPSE_TEST_KEY'] = $value;
                $this->kernel->shutdown();
                $this->start(new SynapseTestKernel($synapse));
                $editor = $this->kernel->getContainer()->get('test.editor');
                \assert($editor instanceof SettingsEditor);
                $editor->save($settings, 'compte-7');

                [$code, $said] = $this->doctor();
                self::assertSame($expected, $code);
                self::assertSame('' === $value, str_contains($said, $setting.' est vide.'));
                self::assertStringNotContainsString('valeur-reconnaissable', $said);
            }
        } finally {
            unset($_SERVER['SYNAPSE_TEST_KEY']);
        }
    }

    #[TestWith(['%env(string:key:ovh:json:SYNAPSE_TEST_KEY)%', '{"autre":"valeur-reconnaissable"}'])]
    #[TestWith(['%env(trim:file:SYNAPSE_TEST_KEY)%', 'valeur-reconnaissable'])]
    public function testTheDoctorNeverRepeatsAValueThatTheEnvironmentGives(string $setting, string $value): void
    {
        $_SERVER['SYNAPSE_TEST_KEY'] = $value;

        try {
            $this->start(new SynapseTestKernel(['ovh' => ['api_key' => $setting]]));
            $said = $this->doctor()[1];
        } finally {
            unset($_SERVER['SYNAPSE_TEST_KEY']);
        }

        self::assertStringContainsString('À savoir : Il manque à « synapse.platform.ovh » une valeur', $said);
        self::assertStringNotContainsString('valeur-reconnaissable', $said);
    }

    public function testAnApplicationThatOnlyAsksQuestionsIsToldNothingIsMissing(): void
    {
        $this->start(new SynapseTestKernel());

        self::assertSame([Command::SUCCESS, "Les réglages permettent à chaque usage de partir et d'être compté.\n"], $this->doctor());
    }

    public function testAnApplicationWithItsPagesAndItsChatWiredIsToldNothingIsMissing(): void
    {
        $this->start(new SynapseTestKernel(['admin' => ['role' => null]], withChat: true));

        self::assertSame([Command::SUCCESS, "Les réglages permettent à chaque usage de partir et d'être compté.\n"], $this->doctor());
    }

    #[RunInSeparateProcess]
    public function testTheDoctorOnlyMentionsAChatWiredWithoutAssetMapper(): void
    {
        self::hide('Symfony\Component\AssetMapper\\');
        $this->start(new SynapseTestKernel(['admin' => ['role' => null]], withChat: true));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('À savoir : la fenêtre de discussion est branchée sans AssetMapper.', $said);
        self::assertStringContainsString('composer require symfony/asset-mapper', $said);
    }

    #[RunInSeparateProcess]
    public function testTheDoctorNamesThePackageThatGivesThePagesTheirStyleSheets(): void
    {
        self::hide('Symfony\Component\Asset\\', 'Symfony\Component\AssetMapper\\');
        $this->start(new SynapseTestKernel(['admin' => ['role' => null]], withChat: true));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('Il manque aux pages de suivi de l\'IA symfony/asset : composer require symfony/asset', $said);
    }

    #[RunInSeparateProcess]
    public function testTheDoctorOnlyMentionsPagesWiredWithoutTheTranslations(): void
    {
        self::hide('Symfony\Component\Translation\\');
        $this->start(new SynapseTestKernel(['admin' => ['role' => null]], withChat: true));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('composer require symfony/translation', $said);
    }

    public function testTheDoctorNamesTheRoutesImportedWithoutWhatTheyAskFor(): void
    {
        $this->start(new SynapseTestKernel(['admin' => ['role' => null]], routes: ['admin.php', 'chat.php', 'oauth.php']));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('Il manque aux pages de suivi de l\'IA symfony/twig-bundle : composer require symfony/twig-bundle', $said);
        self::assertStringContainsString('sous synapse.chat.setup', $said);
        self::assertStringContainsString('écrire synapse.mcp_oauth', $said);
        self::assertStringNotContainsString('AssetMapper', $said);
    }

    public function testTheDoctorNamesALayoutThatNoTemplateHolds(): void
    {
        $this->start(new SynapseTestKernel(['admin' => ['role' => null, 'layout' => 'suivi/absent.html.twig']], withChat: true));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('synapse.admin.layout nomme le gabarit « suivi/absent.html.twig », qui n\'existe pas : les pages de suivi de l\'IA ne s\'affichent pas.', $said);
    }

    public function testAMissingLayoutOfTheChatIsOnlyMentionedBecauseItsWindowMayBeAllThatServes(): void
    {
        $this->start(new SynapseTestKernel(['admin' => ['role' => null], 'chat' => ['layout' => 'absente.html.twig']], withChat: true));

        [$code, $said] = $this->doctor();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('À savoir : synapse.chat.layout nomme le gabarit « absente.html.twig », qui n\'existe pas : les pages entières de la discussion (chat.php) ne s\'affichent pas.', $said);
    }

    /**
     * @param list<class-string> $routed
     * @param list<string>       $faults les réglages dont le gabarit absent fait échouer le contrôle
     * @param list<string>       $notes  ceux dont il est seulement parlé
     */
    #[TestWith([[], [], []])]
    #[TestWith([[ApiController::class], [], []])]
    #[TestWith([[ChatController::class], [], ['synapse.chat.layout']])]
    #[TestWith([[MemoryController::class], [], ['synapse.chat.layout']])]
    #[TestWith([[RegistrationController::class], ['synapse.chat.layout'], []])]
    #[TestWith([[AdminController::class], ['synapse.admin.layout'], []])]
    public function testALayoutIsLookedForOnlyWhenAnImportedPageExtendsIt(array $routed, array $faults, array $notes): void
    {
        $routes = new RouteCollection();

        foreach ($routed as $class) {
            $routes->add($class, new Route('/'.\count($routes), ['_controller' => [$class, 'page']]));
        }

        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);
        $services = array_fill_keys([...$routed, 'csrf', 'assets', 'translator', 'asset_mapper'], static fn (): \stdClass => new \stdClass());
        $services += ['router' => static fn (): RouterInterface => $router, 'twig' => static fn (): Environment => new Environment(new ArrayLoader())];

        $wiring = new Wiring(new ServiceLocator($services), null, null, layouts: ['admin' => 'absent.html.twig', 'chat' => 'absent.html.twig']);
        $settings = static fn (array $sentences): array => array_map(static fn (string $sentence): string => explode(' nomme le gabarit « absent.html.twig »', $sentence)[0], $sentences);

        self::assertSame($faults, $settings($wiring->faults()));
        self::assertSame($notes, $settings($wiring->notes()));
    }

    public function testTheDoctorAndThePageSayThatARoleIsAskedWithoutTheSecurityOfSymfony(): void
    {
        $this->start(new SynapseTestKernel(withChat: true));
        $sentence = 'Les pages de suivi de l\'IA demandent le droit « ROLE_ADMIN » (synapse.admin.role), et la sécurité de Symfony n\'est pas branchée : composer require symfony/security-bundle';

        [$code, $said] = $this->doctor();

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString($sentence, $said);

        $page = $this->kernel->handle(Request::create('/ia/'));
        self::assertSame(403, $page->getStatusCode());
        self::assertStringContainsString($sentence, html_entity_decode((string) $page->getContent(), \ENT_QUOTES));
    }

    #[RunInSeparateProcess]
    public function testWithoutTheFormTokensTheApplicationStartsAndThePageAndTheDoctorNameThePackageToAdd(): void
    {
        self::hide('Symfony\Component\Security\Csrf\\');
        $sentence = 'Il manque aux pages de suivi de l\'IA symfony/twig-bundle et symfony/security-csrf : composer require symfony/twig-bundle symfony/security-csrf';

        $this->start(new SynapseTestKernel(['admin' => ['role' => null]], routes: ['admin.php']));

        [$code, $said] = $this->doctor();
        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString($sentence, $said);

        $page = $this->kernel->handle(Request::create('/admin/'));
        self::assertSame(500, $page->getStatusCode());
        self::assertStringContainsString('symfony/security-csrf : composer require', html_entity_decode((string) $page->getContent(), \ENT_QUOTES));
    }

    public function testThePagesSayWhichSettingOpensTheFormTokensWhenThePackageIsThere(): void
    {
        self::assertStringContainsString('csrf_protection: true', AdminController::missing(true, false));
    }

    public function testTheDoctorLooksForEveryTableThePackageDescribesToDoctrine(): void
    {
        $this->kernel = new SynapseTestKernel(['added_servers' => ['enabled' => true, 'permission' => 'ROLE_USER', 'application' => 'Appli']]);
        $this->kernel->boot();
        $said = $this->doctor()[1];

        foreach ($this->manager()->getMetadataFactory()->getAllMetadata() as $entity) {
            if (str_contains($said, $entity->getTableName())) {
                new SchemaTool($this->manager())->createSchema([$entity]);
            }
        }

        $said .= $this->doctor()[1];

        foreach ($this->manager()->getMetadataFactory()->getAllMetadata() as $entity) {
            // L'ancienne table des notes ne sert plus.
            if ('synapse_memory' !== $entity->getTableName()) {
                self::assertMatchesRegularExpression('/\b'.$entity->getTableName().'\b/', $said);
            }
        }
    }

    public function testTheDoctorRunsAProgramInTheSandboxWhileItsOptionIsOn(): void
    {
        $sandbox = new FakeSandbox();

        try {
            $this->start(new SynapseTestKernel(['common_tools' => ['run_code'], 'code_sandbox' => $sandbox->socket]));
            [$code, $said] = $this->doctor();
            self::assertSame(Command::SUCCESS, $code, $said);
            self::assertStringNotContainsString('run_code', $said);
        } finally {
            $sandbox->stop();
        }

        [$code, $said] = $this->doctor();
        self::assertSame(Command::FAILURE, $code, 'le service arrêté se dit');
        self::assertStringContainsString('Le bac à sable de l\'outil run_code n\'exécute rien', $said);

        $editor = $this->kernel->getContainer()->get('test.editor');
        \assert($editor instanceof SettingsEditor);
        $editor->save(['features' => ['run_code' => 'off']] + SynapseTestKernel::settings(), 'compte-7');
        self::assertSame(Command::SUCCESS, $this->doctor()[0], 'une option coupée ne demande rien');
    }

    public function testTheDoctorSaysThatTheToolThatRunsCodeWaitsForItsAddress(): void
    {
        $this->start(new SynapseTestKernel(['common_tools' => ['run_code']]));
        [$code, $said] = $this->doctor();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('À savoir : l\'outil run_code est demandé sans l\'adresse du bac à sable', $said);
    }

    public function testTheDoctorAsksTheBrowserWhetherItIsReadyWhileItsOptionIsOn(): void
    {
        $browser = new FakeBrowser();
        $browser->will(['error' => 'Une adresse commence par https:// ou http://.']);

        try {
            $this->start(new SynapseTestKernel(['common_tools' => ['browse_web'], 'browsing_purpose' => 'research', 'browser' => $browser->socket]));
            [$code, $said] = $this->doctor();
            self::assertSame(Command::SUCCESS, $code, $said);
            self::assertStringNotContainsString('browse_web', $said);

            $browser->will(['error' => 'Le relais ne répond pas.', 'closed' => true]);
            [$code] = $this->doctor();
            self::assertSame(Command::FAILURE, $code, 'un navigateur sans son relais n\'ouvre rien');
        } finally {
            $browser->stop();
        }

        [$code, $said] = $this->doctor();
        self::assertSame(Command::FAILURE, $code, 'le service arrêté se dit');
        self::assertStringContainsString('Le navigateur de l\'outil browse_web ne répond pas', $said);

        $editor = $this->kernel->getContainer()->get('test.editor');
        \assert($editor instanceof SettingsEditor);
        $editor->save(['features' => ['browse_web' => 'off']] + SynapseTestKernel::settings(), 'compte-7');
        self::assertSame(Command::SUCCESS, $this->doctor()[0], 'une option coupée ne demande rien');
    }

    public function testTheDoctorSaysThatTheToolThatReadsPagesWaitsForItsAddress(): void
    {
        $this->start(new SynapseTestKernel(['common_tools' => ['browse_web'], 'browsing_purpose' => 'research']));
        [$code, $said] = $this->doctor();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('À savoir : l\'outil browse_web est demandé sans l\'adresse du navigateur', $said);
    }

    /**
     * Cache les classes de ces paquets, comme dans une application qui ne les a pas installés.
     */
    private static function hide(string ...$namespaces): void
    {
        $loaders = spl_autoload_functions();
        array_map(spl_autoload_unregister(...), $loaders);
        spl_autoload_register(static function (string $class) use ($loaders, $namespaces): void {
            foreach (array_any($namespaces, static fn (string $hidden): bool => str_starts_with($class, $hidden)) ? [] : $loaders as $loader) {
                $loader($class);
            }
        });
    }

    /**
     * @param list<string> $without les tables à retirer de la base
     */
    private function start(SynapseTestKernel $kernel, array $without = []): void
    {
        $this->kernel = $kernel;
        $kernel->boot();
        $manager = $this->manager();
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $editor = $kernel->getContainer()->get('test.editor');
        \assert($editor instanceof SettingsEditor);
        $editor->save(SynapseTestKernel::settings(), 'compte-7');

        foreach ($without as $table) {
            $this->connection()->executeStatement('DROP TABLE '.$table);
        }
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{int, string}
     */
    private function doctor(array $input = []): array
    {
        \assert(null !== $this->kernel);
        $tester = new CommandTester(new Application($this->kernel)->find('synapse:doctor'));

        return [$tester->execute($input), $tester->getDisplay(true)];
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function manager(): EntityManagerInterface
    {
        \assert(null !== $this->kernel);
        $manager = $this->kernel->getContainer()->get('doctrine.orm.entity_manager');
        \assert($manager instanceof EntityManagerInterface);

        return $manager;
    }
}
