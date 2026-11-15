<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Authorization\Authorizer;
use ArnaudMoncondhuy\Authorization\Scope\SystemIdentity;
use ArnaudMoncondhuy\Synapse\Bridge\Authorization\AuthorizationGate;
use ArnaudMoncondhuy\Synapse\Gate;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Core\User\UserProviderInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\abstract_arg;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Le juge des droits, monté quand l'application a le bundle d'autorisation. Une application qui
 * juge autrement redéfinit l'alias du contrat.
 */
return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set('synapse.gate.authorization', AuthorizationGate::class)
            ->args([
                service(SystemIdentity::class),
                service(Authorizer::class),
                service(UserProviderInterface::class),
                abstract_arg('les droits réclamés par chaque outil, posés par RegisterToolPermissionsPass'),
                service('security.token_storage'),
            ])

        ->alias(Gate::class, 'synapse.gate.authorization');
};
