<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Bridge\Console\RecoverRunsCommand;
use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(RecoverRunsCommand::class)
            ->args([service(Synapse::class)])
            ->tag('console.command');
};
