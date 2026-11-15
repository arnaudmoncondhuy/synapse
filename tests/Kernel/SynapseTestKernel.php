<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Kernel;

use ArnaudMoncondhuy\Synapse\Engine\Agents;
use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use ArnaudMoncondhuy\Synapse\Gate;
use ArnaudMoncondhuy\Synapse\SynapseBundle;
use ArnaudMoncondhuy\Synapse\Testing\FixedGate;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryThreadStore;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\BundleInterface;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Une application minuscule mais réelle, qui enregistre le bundle comme le ferait un projet.
 *
 * C'est le seul endroit où le moteur est éprouvé branché dans un conteneur compilé. Chaque
 * jeu de réglages a son dossier de cache : deux noyaux qui le partageraient reliraient un
 * conteneur compilé pour l'autre, et les refus ne se joueraient pas.
 */
final class SynapseTestKernel extends Kernel implements CompilerPassInterface
{
    /**
     * @param array<string, mixed> $synapse   la configuration du moteur
     * @param list<class-string>   $tools     les classes d'outils que l'application déclare
     * @param bool                 $store     faux pour une application qui n'a nulle part où écrire
     * @param bool                 $gate      faux pour une application sans juge des droits
     * @param bool                 $messenger vrai pour une application qui a une file de messages
     */
    public function __construct(
        private readonly array $synapse = [],
        private readonly array $tools = [],
        private readonly bool $store = true,
        private readonly bool $gate = true,
        private readonly bool $messenger = false,
    ) {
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
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'secret' => 'test',
                'test' => true,
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
                'messenger' => ['enabled' => $this->messenger],
            ]);
            $container->loadFromExtension('synapse', $this->synapse);

            $container->register(PlatformInterface::class)
                ->setFactory([MockPlatformFactory::class, 'createPlatform'])
                ->setArguments(['Bonjour.']);

            foreach ($this->tools as $tool) {
                $container->register($tool)->setAutoconfigured(true);
            }

            if ($this->store) {
                $container->register(InMemoryThreadStore::class);
                $container->setAlias(ThreadStore::class, InMemoryThreadStore::class);
            }

            if ($this->gate) {
                $container->register(FixedGate::class);
                $container->setAlias(Gate::class, FixedGate::class);
            }
        });
    }

    /**
     * Rend le moteur lisible depuis un test : une application le reçoit par injection.
     */
    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(Synapse::class)) {
            $container->getDefinition(Synapse::class)->setPublic(true);
        }

        if ($container->hasDefinition(Agents::class)) {
            $container->getDefinition(Agents::class)->setPublic(true);
        }

        if ($container->hasAlias(ThreadStore::class)) {
            $container->getAlias(ThreadStore::class)->setPublic(true);
        }
    }

    /**
     * Le dossier du projet est pris dans `var/` : le framework y écrit ce qu'il génère pour une
     * application, et rien de cela n'appartient au paquet.
     */
    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2).'/var/test-kernel';
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/'.hash('xxh128', serialize([$this->synapse, $this->tools, $this->store, $this->gate, $this->messenger]));
    }
}
