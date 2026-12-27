<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\DesignSystem\DesignSystemBundle;
use ArnaudMoncondhuy\Synapse\Bridge\Anthropic\ClaudeCatalog;
use ArnaudMoncondhuy\Synapse\BusyTimes;
use ArnaudMoncondhuy\Synapse\ChatOpenings;
use ArnaudMoncondhuy\Synapse\Demo\Tool\CloseRecordTool;
use ArnaudMoncondhuy\Synapse\Demo\Tool\ListRecordsTool;
use ArnaudMoncondhuy\Synapse\Demo\Tool\LookUpRecordTool;
use ArnaudMoncondhuy\Synapse\ImageStore;
use ArnaudMoncondhuy\Synapse\SynapseBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Symfony\AI\Platform\Bridge\Anthropic\Factory;
use Symfony\AI\Platform\Platform;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\UX\StimulusBundle\StimulusBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Une application de démonstration : la fenêtre de discussion sous ses trois formes, et les pages
 * de suivi de l'IA, sur un faux modèle.
 *
 * Une clé `ANTHROPIC_API_KEY`, dans l'environnement ou dans `.env.local`, branche en plus Claude
 * (`demo.anthropic`), dont l'échange brut est tracé ; `settings.claude.json` le sert alors aux
 * trois rôles.
 *
 * Les calculs en Python passent par le bac à sable que lance `demo/compose.yaml` ; sans lui,
 * l'assistant répond qu'il n'a pas pu calculer.
 *
 * `DEMO_WORKER=1` fait répondre la discussion hors de la requête ({@see DemoQueue}).
 * `DEMO_CIPHER=1` range les conversations chiffrées ({@see DemoCipher}).
 */
final class DemoKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct()
    {
        parent::__construct('dev', true);
        self::vertexProject($this->getProjectDir());
    }

    /**
     * @return iterable<\Symfony\Component\DependencyInjection\Kernel\BundleInterface>
     */
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new DoctrineBundle();
        yield new StimulusBundle();
        yield new DesignSystemBundle();
        yield new SynapseBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir().(self::withWorker() ? '-worker' : '').(self::withCipher() ? '-cipher' : '');
    }

    private static function withWorker(): bool
    {
        return '1' === getenv('DEMO_WORKER');
    }

    private static function withCipher(): bool
    {
        return '' !== (string) getenv('DEMO_CIPHER');
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'demo',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'session' => ['handler_id' => null, 'storage_factory_id' => 'session.storage.factory.native'],
            'csrf_protection' => true,
            'asset_mapper' => ['paths' => ['assets/']],
            'translator' => ['default_path' => '%kernel.project_dir%/translations', 'fallbacks' => ['fr']],
            'default_locale' => 'fr',
        ]);

        $container->extension('twig', ['default_path' => '%kernel.project_dir%/templates']);

        $container->extension('doctrine', [
            'dbal' => ['url' => 'sqlite:///%kernel.project_dir%/var/demo.sqlite'],
            'orm' => ['use_schema_editor_api' => true],
        ]);

        $key = self::local($this->getProjectDir(), 'ANTHROPIC_API_KEY');
        $vertex = self::vertexProject($this->getProjectDir());
        $platforms = ['demo.platform'];
        $worker = self::withWorker();

        if (null !== $key) {
            $platforms[] = 'demo.anthropic';
        }

        $container->extension('synapse', [
            'purposes' => DemoPurpose::class,
            'platforms' => $platforms,
            'traces' => null === $key ? [] : ['http_clients' => ['demo.anthropic_http']],
            'chat' => ['setup' => DemoSetup::class, 'layout' => 'base.html.twig', 'files' => ['types' => ['text/*']]],
            'file_text' => ['chat' => true],
            'code_sandbox' => '%kernel.project_dir%/var/sandbox/socket',
            'browser' => '%kernel.project_dir%/var/browser/socket',
            'browsing_purpose' => DemoPurpose::Reading->value,
            'speech_purpose' => DemoPurpose::Voice->value,
            'image_purpose' => DemoPurpose::Image->value,
            'common_tools' => ['ask_person', 'read_attachment', 'remember', 'report_missing', 'find_free_slots', 'delegate', 'generate_image', 'schedule_task', 'run_code', 'browse_web'],
            'working_hours' => ['timezone' => 'Europe/Paris', 'days' => [1, 2, 3, 4, 5, 6], 'from' => '08:00', 'to' => '18:00'],
            'referenced_files' => DemoFiles::class,
            'tool_places' => [
                'close_record' => ['dossier'],
                'look_up_record' => ['dossier', 'atelier'],
                'list_records' => ['atelier'],
                'find_free_slots' => ['atelier'],
                'delegate' => ['atelier'],
                'generate_image' => ['atelier'],
                'ask_person' => ['dossier', 'atelier'],
                'read_attachment' => ['dossier', 'atelier'],
                'report_missing' => ['dossier', 'atelier'],
                'remember' => ['dossier', 'atelier'],
                'schedule_task' => ['dossier', 'atelier'],
                'run_code' => ['dossier', 'atelier'],
                'browse_web' => ['dossier', 'atelier'],
            ],
            'tasks' => ['timezone' => 'Europe/Paris'],
            'admin' => ['layout' => 'base.html.twig', 'role' => null],
        ] + (null === $vertex ? [] : ['vertex' => ['project_id' => $vertex]]) + ($worker ? ['answer_queue' => DemoQueue::class] : []) + (self::withCipher() ? ['conversation_cipher' => DemoCipher::class] : []));

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(DemoSetup::class)->autowire();
        $services->set(DemoFiles::class);
        $services->alias(ChatOpenings::class, DemoSetup::class);
        $services->set(DemoController::class)->public()->tag('controller.service_arguments');
        $services->set(LookUpRecordTool::class);
        $services->set(CloseRecordTool::class);
        $services->set(ListRecordsTool::class);
        $services->set(QuoteHelper::class);
        $services->set(DemoBusyTimes::class);
        $services->alias(BusyTimes::class, DemoBusyTimes::class);
        $services->set(DemoWake::class);
        $services->set(DemoTasks::class);
        $services->set(DemoNavigation::class);
        $services->set(DemoImages::class)->args(['%kernel.project_dir%/var/images']);
        $services->alias(ImageStore::class, DemoImages::class);
        $services->set('demo.platform', Platform::class)->factory([DemoModel::class, 'create']);

        if ($worker) {
            $services->set(DemoQueue::class)->args(['%kernel.project_dir%']);
            $services->set(DemoWorker::class);
        }

        if (self::withCipher()) {
            $services->set(DemoCipher::class);
        }

        if (null !== $key) {
            $services->set('demo.anthropic_http', HttpClientInterface::class)->factory([HttpClient::class, 'create']);
            $services->set('demo.anthropic', Platform::class)
                ->factory([Factory::class, 'createPlatform'])
                ->args([$key, service('demo.anthropic_http'), inline_service(ClaudeCatalog::class)]);
        }
    }

    /**
     * Une valeur de l'environnement, sinon celle de `.env.local`.
     */
    private static function local(string $projectDir, string $name): ?string
    {
        $value = getenv($name);

        if (\is_string($value) && '' !== $value) {
            return $value;
        }

        $file = $projectDir.'/.env.local';

        if (!is_file($file)) {
            return null;
        }

        foreach ((array) file($file, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) as $line) {
            if (preg_match('/^'.preg_quote($name, '/').'=["\']?([^"\'\s]+)/', (string) $line, $found)) {
                return $found[1];
            }
        }

        return null;
    }

    /**
     * Le projet Google de Vertex AI, quand un compte de service lisible le sert : son fichier est
     * alors donné à la bibliothèque de Google, qui le lit dans l'environnement.
     */
    private static function vertexProject(string $projectDir): ?string
    {
        $credentials = self::local($projectDir, 'GOOGLE_APPLICATION_CREDENTIALS');
        $project = self::local($projectDir, 'VERTEX_AI_PROJECT_ID');

        if (null === $credentials || null === $project || !is_readable($credentials)) {
            return null;
        }

        putenv('GOOGLE_APPLICATION_CREDENTIALS='.$credentials);

        return $project;
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@SynapseBundle/config/routes/chat.php')->prefix('/assistant');
        $routes->import('@SynapseBundle/config/routes/admin.php')->prefix('/ia');
        $routes->import('@SynapseBundle/config/routes/api.php')->prefix('/api/assistant');
        $routes->import('@DesignSystemBundle/config/routes.php')->prefix('/styleguide');
        $routes->add('demo_home', '/')->controller([DemoController::class, 'home']);
        $routes->add('demo_repairs', '/reparations')->controller([DemoController::class, 'repairs']);
        $routes->add('demo_image', '/images/{name}')->controller([DemoController::class, 'image'])->requirements(['name' => '[0-9a-f-]{36}\\.(png|jpg|webp)'])->methods(['GET']);
        $routes->add('demo_repair', '/reparations/{reference}')->controller([DemoController::class, 'repair'])->requirements(['reference' => 'R-\d{4}-\d{3}']);
    }
}
