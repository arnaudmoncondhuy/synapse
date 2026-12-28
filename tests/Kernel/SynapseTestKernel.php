<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Kernel;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\Authorship;
use ArnaudMoncondhuy\Synapse\Agent\QuestionQueue;
use ArnaudMoncondhuy\Synapse\Agent\ToolConsents;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\TokenAuthenticator;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatScreen;
use ArnaudMoncondhuy\Synapse\Bursts;
use ArnaudMoncondhuy\Synapse\BusyTimes;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallTraces;
use ArnaudMoncondhuy\Synapse\ChatOpenings;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversation\HeldAnswers;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\FactMemories;
use ArnaudMoncondhuy\Synapse\Facts;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\FileText;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ImageStore;
use ArnaudMoncondhuy\Synapse\Initiatives;
use ArnaudMoncondhuy\Synapse\KeptWords;
use ArnaudMoncondhuy\Synapse\McpAgents;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\Memory\FactRevision;
use ArnaudMoncondhuy\Synapse\Memory\MemoryIndex;
use ArnaudMoncondhuy\Synapse\Memory\MemorySearch;
use ArnaudMoncondhuy\Synapse\MemoryChunks;
use ArnaudMoncondhuy\Synapse\MissingReports;
use ArnaudMoncondhuy\Synapse\ModelRests;
use ArnaudMoncondhuy\Synapse\PrivateNames;
use ArnaudMoncondhuy\Synapse\PromptStore;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SynapseBundle;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FixedBusyTimes;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FixedPrivateNames;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\HeardEvents;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\KeptImages;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ScriptedPlatform;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestChatOpenings;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestChatSetup;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestFiles;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestHelper;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestTasks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestWake;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\DeleteNoteTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\ToolPlaces;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use League\Bundle\OAuth2ServerBundle\LeagueOAuth2ServerBundle;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\AI\Platform\Platform;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Un noyau minimal : le cadre, Doctrine sur une base en mémoire, et le paquet.
 */
final class SynapseTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed>        $synapse   ce qui remplace ou complète la configuration de base
     * @param bool|class-string<TaskList> $withTasks vrai pour les tâches d'essai, ou la liste de tâches à déclarer
     * @param array<string, class-string> $services  des services de l'application, publics, par leur identifiant
     * @param array<string, string>       $aliases   des alias de l'application, comme dans son services_test.yaml
     * @param string                      $database  l'adresse de la base : en mémoire, ou un fichier que plusieurs processus se partagent
     * @param list<string>                $routes    des fichiers de config/routes importés sans rien brancher de ce qu'ils demandent
     */
    public function __construct(
        private readonly array $synapse = [],
        private readonly bool $withPlatform = true,
        private readonly bool $withBackends = false,
        private readonly bool $withClock = false,
        private readonly bool $withChat = false,
        bool $debug = true,
        private readonly bool $withOauth = false,
        private readonly bool|string $withTasks = false,
        private readonly bool $withMcp = false,
        private readonly array $services = [],
        private readonly array $aliases = [],
        private readonly string $database = 'sqlite:///:memory:',
        private readonly array $routes = [],
    ) {
        parent::__construct('test', $debug);
    }

    /**
     * @return iterable<\Symfony\Component\DependencyInjection\Kernel\BundleInterface>
     */
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();

        if ($this->withChat) {
            yield new TwigBundle();
        }

        if ($this->withOauth) {
            yield new SecurityBundle();
            yield new LeagueOAuth2ServerBundle();
        }

        if ($this->withMcp) {
            yield new McpBundle();
        }

        yield new SynapseBundle();
    }

    /**
     * Le dossier de cette série de tests, à elle seule : deux séries lancées en même temps ne se
     * gênent pas. Il s'efface à la fin.
     */
    public static function folder(): string
    {
        static $folder = null;

        if (null === $folder) {
            $folder = sys_get_temp_dir().'/synapse-test-'.getmypid();
            register_shutdown_function(static fn () => new Filesystem()->remove($folder));
        }

        return $folder;
    }

    public function getCacheDir(): string
    {
        return self::folder().'/'.md5(serialize([$this->synapse, $this->withPlatform, $this->withBackends, $this->withClock, $this->withChat, $this->debug, $this->withOauth, $this->withTasks, $this->withMcp, $this->services, $this->aliases, $this->database, $this->routes]));
    }

    public function getProjectDir(): string
    {
        return self::folder().'/project';
    }

    public function getLogDir(): string
    {
        return self::folder().'/log';
    }

    /**
     * @return array<string, mixed>
     */
    public static function baseConfig(): array
    {
        return [
            'purposes' => TestPurpose::class,
            'platforms' => ['test.platform'],
        ];
    }

    /**
     * Des réglages complets, tels qu'un fichier d'import les donne.
     *
     * @return array<string, mixed>
     */
    public static function settings(): array
    {
        $price = ['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0];

        return [
            'zones' => ['default' => 'any'],
            'roles' => [
                'light' => ['model' => 'scripted-light', 'thinking' => 'low'],
                'standard' => ['model' => 'scripted-light'],
                'strong' => ['model' => 'scripted-strong', 'thinking' => 'high'],
                'voice' => ['model' => 'scripted-voice'],
            ],
            'models' => [
                'scripted-light' => ['platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => [$price]],
                'scripted-strong' => ['model' => 'scripted-strong-5-5', 'platform' => 'test.platform', 'family' => 'claude', 'prices' => [$price]],
                'scripted-voice' => ['platform' => 'test.platform', 'family' => 'gemini', 'voice' => 'Sulafat', 'prices' => [$price]],
            ],
            'ceilings' => ['daily' => 1.5],
        ];
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        if ($this->withChat) {
            $routes->import(\dirname(__DIR__, 2).'/config/routes/chat.php')->prefix('/assistant');
            $routes->import(\dirname(__DIR__, 2).'/config/routes/admin.php')->prefix('/ia');
            $routes->import(\dirname(__DIR__, 2).'/config/routes/api.php')->prefix('/api/assistant');
            $routes->add('app_prompts', '/consignes')->controller(PromptsPage::class);
        }

        foreach ($this->routes as $file) {
            $routes->import(\dirname(__DIR__, 2).'/config/routes/'.$file)->prefix('/'.basename($file, '.php'));
        }

        if ($this->withOauth) {
            $routes->import(\dirname(__DIR__, 2).'/config/routes/oauth.php');
            $routes->import('@LeagueOAuth2ServerBundle/config/routes.php')->prefix('/oauth');
            $routes->add('mcp', '/mcp')->controller(McpProbe::class);
        }

        if ($this->withMcp) {
            $routes->add('mcp_server', '/mcp')->controller('mcp.server.synapse.controller::handle')->methods(['GET', 'POST', 'DELETE', 'OPTIONS']);
        }
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'test',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
        ]);

        $container->extension('doctrine', [
            'dbal' => ['url' => $this->database],
            'orm' => ['use_schema_editor_api' => true, 'auto_mapping' => true, 'validate_xml_mapping' => true],
        ]);

        $synapse = array_replace(self::baseConfig(), $this->synapse);

        if ($this->withChat) {
            $container->extension('framework', [
                'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
                'csrf_protection' => true,
                'router' => ['utf8' => true],
            ]);
            $container->extension('twig', ['default_path' => __DIR__.'/../Fixture/templates']);
            $synapse['chat'] = ['setup' => TestChatSetup::class, 'layout' => 'base.html.twig', ...(\is_array($this->synapse['chat'] ?? null) ? $this->synapse['chat'] : [])];
            $container->services()->set(TestChatSetup::class)->public();
            $container->services()->set(TestFiles::class)->public();
            $container->services()->set(DeleteNoteTool::class)->autoconfigure();
            $container->services()->set(TestWake::class)->autoconfigure()->public();
            $container->services()->alias('test.chat_screen', ChatScreen::class)->public();
            $container->services()->set(TestHelper::class)->autoconfigure();
            $container->services()->set(ChatOpenings::class, TestChatOpenings::class);
        }

        if ($this->withOauth) {
            $this->configureOauth($container);
            $synapse['mcp_oauth'] = ['application' => 'Appli'];
        }

        if ($this->withMcp) {
            $container->extension('mcp', ['servers' => ['synapse' => [
                'version' => '1.0.0',
                'instructions' => 'Le serveur d\'essai.',
                'registry' => ['tools' => ['*']],
                'transports' => ['http' => true],
                'session' => ['store' => 'file'],
            ]]]);
            $synapse['mcp_server'] = true;
        }

        $container->extension('synapse', $synapse);

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->alias('test.gateway', Gateway::class)->public();
        $services->alias('test.call_log', CallLog::class)->public();
        $services->alias('test.call_traces', CallTraces::class)->public();
        $services->alias('test.settings_store', SettingsStore::class)->public();
        $services->alias('test.editor', SettingsEditor::class)->public();
        $services->alias('test.prompt_store', PromptStore::class)->public();
        $services->alias('test.assistant', Assistant::class)->public();
        $services->alias('test.features', Features::class)->public();
        $services->alias('test.protections', Protections::class)->public();
        $services->alias('test.tool_consents', ToolConsents::class)->public();
        $services->alias('test.held_answers', HeldAnswers::class)->public();
        $services->alias('test.toolbox', 'synapse.toolbox')->public();
        $services->alias('test.tool_places', ToolPlaces::class)->public();
        $services->alias('test.mcp_calls', McpCalls::class)->public();
        $services->alias('test.missing_reports', MissingReports::class)->public();
        $services->alias('test.model_rests', ModelRests::class)->public();
        $services->alias('test.chat', Chat::class)->public();
        $services->alias('test.conversations', Conversations::class)->public();
        $heard = $services->set('test.heard_events', HeardEvents::class)->public();

        foreach (HeardEvents::EVENTS as $event) {
            $heard->tag('kernel.event_listener', ['event' => $event, 'method' => 'hear']);
        }

        $services->alias('test.scheduled_tasks', ScheduledTasks::class)->public();
        $services->alias('test.initiatives', Initiatives::class)->public();
        $services->alias('test.kept_words', KeptWords::class)->public();
        $services->alias('test.facts', Facts::class)->public();
        $services->alias('test.fact_memories', FactMemories::class)->public();
        $services->alias('test.fact_revision', FactRevision::class)->public();
        $services->alias('test.memory_search', MemorySearch::class)->public();
        $services->alias('test.memory_chunks', MemoryChunks::class)->public();
        $services->alias('test.memory_index', MemoryIndex::class)->public();

        foreach ($this->services as $id => $class) {
            $services->set($id, $class)->autoconfigure()->public();
        }

        foreach ($this->aliases as $id => $target) {
            $services->alias($id, $target);
        }

        $services->set(LookUpTool::class)->autoconfigure();

        if ($this->withChat) {
            $services->alias('test.twig', 'twig')->public();
            $services->alias('test.request_stack', 'request_stack')->public();
            $services->set(PromptsPage::class)->public()->args([service('twig')]);
        }

        if (true === ($this->synapse['mcp_server'] ?? false)) {
            $services->alias('test.mcp_loader', 'synapse.mcp.loader')->public();
        }

        if ($this->withBackends) {
            $services->set(BusyTimes::class, FixedBusyTimes::class);
            $services->set(PrivateNames::class, FixedPrivateNames::class)->args([['Anne Martin']]);
            $services->set(ImageStore::class, KeptImages::class);
            $services->set(TestHelper::class)->autoconfigure();
        }

        if (false !== $this->withTasks) {
            $services->set(true === $this->withTasks ? TestTasks::class : $this->withTasks)->autoconfigure();
        }

        if ($this->withClock) {
            $services->set(ClockInterface::class, MockClock::class)->args(['2026-03-04 10:00:00']);
        }

        $services->alias('test.questions', QuestionQueue::class)->public();
        $services->alias('test.bursts', Bursts::class)->public();
        $services->alias('test.mcp_agents', McpAgents::class)->public();
        $services->alias('test.file_text', FileText::class)->public();
        $services->alias('test.authorship', Authorship::class)->public();

        if ($this->withPlatform) {
            $container->services()
                ->set('test.platform', Platform::class)
                ->factory([ScriptedPlatform::class, 'create']);
        }
    }

    /**
     * Le serveur OAuth, ses clés tirées une fois pour toutes dans le dossier des tests, et deux
     * pare-feu : celui de la personne connectée, et celui du serveur MCP.
     */
    private function configureOauth(ContainerConfigurator $container): void
    {
        $keys = self::folder().'/oauth';

        if (!is_file($keys.'/private.key')) {
            @mkdir($keys, 0o777, true);
            $pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
            \assert(false !== $pair);
            openssl_pkey_export($pair, $private);
            $details = openssl_pkey_get_details($pair);
            \assert(\is_array($details));
            file_put_contents($keys.'/private.key', $private);
            file_put_contents($keys.'/public.key', $details['key']);
            chmod($keys.'/private.key', 0o600);
            chmod($keys.'/public.key', 0o600);
        }

        $container->extension('league_oauth2_server', [
            'authorization_server' => ['private_key' => $keys.'/private.key', 'encryption_key' => 'cle-de-test-cle-de-test-cle-de-t', 'require_code_challenge_for_public_clients' => true, 'enable_password_grant' => false, 'enable_implicit_grant' => false, 'enable_client_credentials_grant' => false, 'enable_device_code_grant' => false],
            'resource_server' => ['public_key' => $keys.'/public.key'],
            'scopes' => ['available' => ['mcp'], 'default' => ['mcp']],
            'persistence' => ['in_memory' => null],
            'client' => ['allow_plaintext_secrets' => false],
        ]);
        $container->extension('security', [
            'providers' => ['people' => ['memory' => ['users' => ['anne@exemple.fr' => ['password' => 'x', 'roles' => ['ROLE_USER']]]]]],
            'firewalls' => [
                'mcp' => ['pattern' => '^/mcp', 'stateless' => true, 'provider' => 'people', 'custom_authenticators' => [TokenAuthenticator::class]],
                'main' => ['lazy' => true, 'provider' => 'people'],
            ],
            'access_control' => [
                ['path' => '^/oauth/authorize', 'roles' => 'ROLE_USER'],
            ],
        ]);
        $container->services()->set(McpProbe::class)->public()->args([service('security.token_storage')]);
        // Le paquet OAuth demande encore le répartiteur d'événements sous son ancien nom.
        $container->services()->alias(\Symfony\Component\EventDispatcher\EventDispatcherInterface::class, 'event_dispatcher');
    }
}
