<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Synapse\Gate;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Refuse une application dont les agents agiraient sans que personne juge de leurs droits.
 */
final class RefuseMissingGatePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(Gate::class)) {
            throw new LogicException(\sprintf("Aucun juge des droits n'est branché : aucun service ne tient le contrat « %s ».\nInstaller arnaudmoncondhuy/authorization, dont le juge se monte seul, ou déclarer un service sous ce nom.", Gate::class));
        }

        if ($container->hasDefinition(RegisterToolPermissionsPass::AUTHORIZATION_GATE) && !$container->has(UserProviderInterface::class)) {
            throw new LogicException(\sprintf("Le juge des droits ne sait pas d'où viennent les comptes : aucun service ne tient « %s ».\nDéclarer un fournisseur de comptes, et un seul, sous « security.providers » : Symfony n'expose ce contrat que dans ce cas.", UserProviderInterface::class));
        }
    }
}
