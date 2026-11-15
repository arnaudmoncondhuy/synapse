<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Bridge\Gemini\GeminiThinking;
use ArnaudMoncondhuy\Synapse\Engine\Agents;
use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use ArnaudMoncondhuy\Synapse\Engine\Transcript;
use ArnaudMoncondhuy\Synapse\Gate;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\abstract_arg;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Les services du moteur, déclarés un à un : rien n'est découvert par balayage.
 */
return static function (ContainerConfigurator $container): void {
    // Les familles de modèles auxquelles le moteur sait dire un niveau de réflexion.
    $container->parameters()->set('synapse.thinking_dialects', [GeminiThinking::class]);

    $container->services()
        ->set('synapse.clock', Clock::class)

        ->set(Transcript::class)

        ->set(Agents::class)
            ->args([abstract_arg('les agents déclarés, posés par AgentServices')])

        ->set(Synapse::class)
            ->args([
                service(ThreadStore::class),
                service(Agents::class),
                service(Gate::class),
                service('synapse.clock'),
                abstract_arg('la taille au-delà de laquelle un résultat d\'outil est coupé, posée par le bundle'),
                abstract_arg('la durée du bail d\'un travail, posée par le bundle'),
                null,
                null,
                service(Transcript::class),
            ]);
};
