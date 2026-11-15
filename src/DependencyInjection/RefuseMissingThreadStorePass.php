<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Synapse\ThreadStore;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * Refuse une application qui n'a nulle part où écrire ses fils.
 *
 * Le moteur ne garde rien en mémoire : sans magasin, aucun travail ne pourrait reprendre.
 */
final class RefuseMissingThreadStorePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if ($container->has(ThreadStore::class)) {
            return;
        }

        throw new LogicException(\sprintf("Le moteur n'a nulle part où écrire ses fils : aucun service ne tient le contrat « %s ».\nInstaller Doctrine (doctrine/doctrine-bundle), dont le magasin se monte seul, ou déclarer un service sous ce nom.", ThreadStore::class));
    }
}
