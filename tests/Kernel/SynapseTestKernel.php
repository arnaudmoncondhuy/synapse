<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Kernel;

use ArnaudMoncondhuy\Synapse\SynapseBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\BundleInterface;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Une application minuscule mais réelle, qui enregistre le bundle comme le ferait un projet.
 *
 * C'est le seul endroit où le moteur est éprouvé branché dans un conteneur compilé.
 */
final class SynapseTestKernel extends Kernel
{
    public function __construct()
    {
        parent::__construct('test', true);
    }

    /**
     * @return iterable<BundleInterface>
     */
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SynapseBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'secret' => 'test',
                'test' => true,
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
            ]);
        });
    }

    /**
     * Le dossier du projet est pris dans `var/` : le framework y écrit ce qu'il génère pour une
     * application, et rien de cela n'appartient au paquet.
     */
    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2).'/var/test-kernel';
    }
}
