<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Kernel;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\BusyTimes;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallTraces;
use ArnaudMoncondhuy\Synapse\ChatOpenings;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ImageStore;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\MissingReports;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SynapseBundle;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FixedBusyTimes;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\KeptImages;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ScriptedPlatform;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestChatOpenings;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestChatSetup;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestFiles;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\DeleteNoteTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\ToolPlaces;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Platform;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Un noyau minimal : le cadre, Doctrine sur une base en mémoire, et le paquet.
 */
final class SynapseTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $synapse ce qui remplace ou complète la configuration de base
     */
    public function __construct(
        private readonly array $synapse = [],
        private readonly bool $withPlatform = true,
        private readonly bool $withBackends = false,
        private readonly bool $withClock = false,
        private readonly bool $withChat = false,
        bool $debug = true,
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

        yield new SynapseBundle();
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/synapse-test/'.md5(serialize([$this->synapse, $this->withPlatform, $this->withBackends, $this->withClock, $this->withChat, $this->debug]));
    }

    public function getProjectDir(): string
    {
        return sys_get_temp_dir().'/synapse-test/project';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/synapse-test/log';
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
                'scripted-strong' => ['platform' => 'test.platform', 'family' => 'claude', 'prices' => [$price]],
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
            'dbal' => ['url' => 'sqlite:///:memory:'],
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
            $container->services()->set(ChatOpenings::class, TestChatOpenings::class);
        }

        $container->extension('synapse', $synapse);

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->alias('test.gateway', Gateway::class)->public();
        $services->alias('test.call_log', CallLog::class)->public();
        $services->alias('test.call_traces', CallTraces::class)->public();
        $services->alias('test.settings_store', SettingsStore::class)->public();
        $services->alias('test.editor', SettingsEditor::class)->public();
        $services->alias('test.assistant', Assistant::class)->public();
        $services->alias('test.toolbox', 'synapse.toolbox')->public();
        $services->alias('test.tool_places', ToolPlaces::class)->public();
        $services->alias('test.mcp_calls', McpCalls::class)->public();
        $services->alias('test.missing_reports', MissingReports::class)->public();
        $services->alias('test.chat', Chat::class)->public();
        $services->alias('test.conversations', Conversations::class)->public();
        $services->set(LookUpTool::class)->autoconfigure();

        if (true === ($this->synapse['mcp_server'] ?? false)) {
            $services->alias('test.mcp_loader', 'synapse.mcp.loader')->public();
        }

        if ($this->withBackends) {
            $services->set(BusyTimes::class, FixedBusyTimes::class);
            $services->set(ImageStore::class, KeptImages::class);
        }

        if ($this->withClock) {
            $services->set(ClockInterface::class, MockClock::class)->args(['2026-03-04 10:00:00']);
        }

        if ($this->withPlatform) {
            $container->services()
                ->set('test.platform', Platform::class)
                ->factory([ScriptedPlatform::class, 'create']);
        }
    }
}
