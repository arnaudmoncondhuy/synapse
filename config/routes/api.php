<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Bridge\Web\ApiController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Les adresses de l'assistant pour une application qui dessine elle-même ses écrans. Une
 * application les branche d'une ligne, sous le préfixe qu'elle choisit, derrière le pare-feu qui
 * reconnaît ses téléphones :
 *
 *     synapse_api:
 *         resource: '@SynapseBundle/config/routes/api.php'
 *         prefix: /api/assistant
 */
return static function (RoutingConfigurator $routes): void {
    $routes->add('synapse_api_settings', '/reglages')->controller([ApiController::class, 'settings'])->methods(['GET']);
    $routes->add('synapse_api_threads', '/fils')->controller([ApiController::class, 'threads'])->methods(['GET']);
    $routes->add('synapse_api_send', '/fils')->controller([ApiController::class, 'send'])->methods(['POST']);
    $routes->add('synapse_api_thread', '/fils/{id}')->controller([ApiController::class, 'thread'])->methods(['GET']);
    $routes->add('synapse_api_decide', '/fils/{id}/decisions')->controller([ApiController::class, 'decide'])->methods(['POST']);
    $routes->add('synapse_api_retry', '/fils/{id}/reprise')->controller([ApiController::class, 'retry'])->methods(['POST']);
    $routes->add('synapse_api_stop', '/fils/{id}/arret')->controller([ApiController::class, 'stop'])->methods(['POST']);
    $routes->add('synapse_api_rename', '/fils/{id}/nom')->controller([ApiController::class, 'rename'])->methods(['POST']);
    $routes->add('synapse_api_trash', '/fils/{id}/corbeille')->controller([ApiController::class, 'trash'])->methods(['POST']);
    $routes->add('synapse_api_file', '/fils/{id}/messages/{message}/fichiers/{place}')
        ->controller([ApiController::class, 'file'])
        ->requirements(['place' => '\d+'])
        ->methods(['GET']);
    $routes->add('synapse_api_speak', '/voix')->controller([ApiController::class, 'speak'])->methods(['POST']);
};
