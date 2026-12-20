<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\FeaturesController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\InitiativesController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\MemoryController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\UsageController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Les adresses de la fenêtre de discussion. Une application les branche d'une ligne, sous le
 * préfixe qu'elle choisit :
 *
 *     synapse_chat:
 *         resource: '@SynapseBundle/config/routes/chat.php'
 *         prefix: /assistant
 */
return static function (RoutingConfigurator $routes): void {
    $routes->add('synapse_chat', '/')
        ->controller([ChatController::class, 'page'])
        ->methods(['GET']);

    $routes->add('synapse_chat_usage', '/consommation')
        ->controller(UsageController::class)
        ->methods(['GET']);

    $routes->add('synapse_chat_features', '/fonctions')
        ->controller(FeaturesController::class)
        ->methods(['GET', 'POST']);

    $routes->add('synapse_chat_memory', '/memoire')
        ->controller([MemoryController::class, 'page'])
        ->methods(['GET']);

    $routes->add('synapse_chat_memory_write', '/memoire/notes')
        ->controller([MemoryController::class, 'write'])
        ->methods(['POST']);

    $routes->add('synapse_chat_memory_forget', '/memoire/{id}/oubli')
        ->controller([MemoryController::class, 'forget'])
        ->methods(['POST'])
        ->requirements(['id' => '[0-9a-f-]{36}']);

    $routes->add('synapse_chat_initiatives', '/reveils')
        ->controller(InitiativesController::class)
        ->methods(['GET']);

    $routes->add('synapse_chat_task_stop', '/reveils/taches/{id}/arret')
        ->controller([InitiativesController::class, 'stop'])
        ->methods(['POST'])
        ->requirements(['id' => '[0-9a-f-]{36}']);

    $routes->add('synapse_chat_thread', '/fil')
        ->controller([ChatController::class, 'thread'])
        ->methods(['GET']);

    $routes->add('synapse_chat_list', '/fils')
        ->controller([ChatController::class, 'list'])
        ->methods(['GET']);

    $routes->add('synapse_chat_threads', '/conversations')
        ->controller([ChatController::class, 'threads'])
        ->methods(['GET']);

    $routes->add('synapse_chat_trash_many', '/conversations/corbeille')
        ->controller([ChatController::class, 'trashMany'])
        ->methods(['POST']);

    $routes->add('synapse_chat_restore_many', '/conversations/restauration')
        ->controller([ChatController::class, 'restoreMany'])
        ->methods(['POST']);

    $routes->add('synapse_chat_send', '/messages')
        ->controller([ChatController::class, 'send'])
        ->methods(['POST']);

    $routes->add('synapse_chat_speech', '/voix')
        ->controller([ChatController::class, 'speak'])
        ->methods(['POST']);

    $routes->add('synapse_chat_decide', '/{id}/decision')
        ->controller([ChatController::class, 'decide'])
        ->methods(['POST'])
        ->requirements(['id' => '[0-9a-f-]{36}']);

    $routes->add('synapse_chat_stop', '/{id}/arret')
        ->controller([ChatController::class, 'stop'])
        ->methods(['POST'])
        ->requirements(['id' => '[0-9a-f-]{36}']);

    $routes->add('synapse_chat_retry', '/{id}/relance')
        ->controller([ChatController::class, 'retry'])
        ->methods(['POST'])
        ->requirements(['id' => '[0-9a-f-]{36}']);

    $routes->add('synapse_chat_rename', '/{id}/nom')
        ->controller([ChatController::class, 'rename'])
        ->methods(['POST'])
        ->requirements(['id' => '[0-9a-f-]{36}']);

    $routes->add('synapse_chat_file', '/{id}/pieces/{message}/{place}')
        ->controller([ChatController::class, 'file'])
        ->methods(['GET'])
        ->requirements(['id' => '[0-9a-f-]{36}', 'message' => '[0-9a-f-]{36}', 'place' => '\d{1,3}']);

    $routes->add('synapse_chat_export', '/{id}/export')
        ->controller([ChatController::class, 'export'])
        ->methods(['GET'])
        ->requirements(['id' => '[0-9a-f-]{36}']);

    $routes->add('synapse_chat_trash', '/{id}/corbeille')
        ->controller([ChatController::class, 'trash'])
        ->methods(['POST'])
        ->requirements(['id' => '[0-9a-f-]{36}']);
};
