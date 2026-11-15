<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Bridge\Messenger\DriveRunHandler;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\MessengerRunQueue;
use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Messenger\MessageBusInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * La file des travaux, montée quand l'application a Symfony Messenger. Une application qui file
 * autrement redéfinit l'alias du contrat.
 */
return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set('synapse.queue.messenger', MessengerRunQueue::class)
            ->args([service(MessageBusInterface::class)])

        ->set(DriveRunHandler::class)
            ->args([service(Synapse::class)])
            ->tag('messenger.message_handler');
};
