<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * Les services du moteur, déclarés un à un : rien n'est découvert par balayage.
 */
return static function (ContainerConfigurator $container): void {
    $container->services()
        ->defaults()
            ->private();
};
