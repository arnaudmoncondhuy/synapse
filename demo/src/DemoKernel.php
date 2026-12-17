<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\DesignSystem\DesignSystemBundle;
use ArnaudMoncondhuy\Synapse\Demo\Tool\CloseRecordTool;
use ArnaudMoncondhuy\Synapse\Demo\Tool\LookUpRecordTool;
use ArnaudMoncondhuy\Synapse\SynapseBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Symfony\AI\Platform\Platform;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\UX\StimulusBundle\StimulusBundle;

/**
 * Une application de démonstration : la fenêtre de discussion sous ses trois formes, sur un faux
 * modèle.
 */
final class DemoKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct()
    {
        parent::__construct('dev', true);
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

        $container->extension('synapse', [
            'purposes' => DemoPurpose::class,
            'platforms' => ['demo.platform'],
            'chat' => ['setup' => DemoSetup::class, 'layout' => 'base.html.twig'],
            'common_tools' => ['ask_person', 'read_attachment', 'report_missing'],
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(DemoSetup::class);
        $services->set(DemoController::class)->public()->tag('controller.service_arguments');
        $services->set(LookUpRecordTool::class);
        $services->set(CloseRecordTool::class);
        $services->set('demo.platform', Platform::class)->factory([DemoModel::class, 'create']);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@SynapseBundle/config/routes/chat.php')->prefix('/assistant');
        $routes->add('demo_home', '/')->controller([DemoController::class, 'home']);
        $routes->add('demo_record', '/fiche')->controller([DemoController::class, 'record']);
    }
}
