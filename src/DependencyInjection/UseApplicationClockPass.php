<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Le paquet lit l'heure sur l'horloge de l'application quand elle en déclare une, et sur l'horloge
 * du système sinon : une horloge figée dans les tests de l'application fige aussi le paquet.
 */
final class UseApplicationClockPass implements CompilerPassInterface
{
    public const string CLOCK = 'synapse.clock';

    public function process(ContainerBuilder $container): void
    {
        if ($container->has(ClockInterface::class)) {
            $container->removeDefinition(self::CLOCK);
            $container->setAlias(self::CLOCK, ClockInterface::class);
        }
    }
}
