<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DbalNoteStore;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DbalThreadStore;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\SchemaListener;
use ArnaudMoncondhuy\Synapse\NoteStore;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Les magasins en base, montés quand l'application a Doctrine. Une application qui range ses fils
 * ou ses notes ailleurs redéfinit l'alias du contrat.
 */
return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(DbalThreadStore::class)
            ->args([service('doctrine.dbal.default_connection'), service('synapse.clock')])
        ->alias(ThreadStore::class, DbalThreadStore::class)

        ->set(DbalNoteStore::class)
            ->args([service('doctrine.dbal.default_connection')])
        ->alias(NoteStore::class, DbalNoteStore::class)

        ->set(SchemaListener::class)
            ->args([service(DbalThreadStore::class), service(DbalNoteStore::class)])
            ->tag('doctrine.event_listener', ['event' => 'postGenerateSchema']);
};
