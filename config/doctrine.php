<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DbalThreadStore;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\SchemaListener;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Le magasin en base, monté quand l'application a Doctrine. Une application qui range ses fils
 * ailleurs redéfinit l'alias du contrat.
 */
return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(DbalThreadStore::class)
            ->args([service('doctrine.dbal.default_connection')])

        ->alias(ThreadStore::class, DbalThreadStore::class)

        ->set(SchemaListener::class)
            ->args([service(DbalThreadStore::class)])
            ->tag('doctrine.event_listener', ['event' => 'postGenerateSchema']);
};
