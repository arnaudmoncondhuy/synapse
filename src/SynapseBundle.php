<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Le point de montage du moteur dans une application.
 *
 * La classe reste à la racine de `src/` : c'est de là qu'`AbstractBundle::getPath()` calcule
 * le chemin de `config/`.
 */
final class SynapseBundle extends AbstractBundle
{
    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('../config/services.php');
    }
}
