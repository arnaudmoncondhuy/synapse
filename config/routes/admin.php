<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Les adresses des pages de suivi de l'IA. Une application les branche d'une ligne, sous le
 * préfixe qu'elle choisit :
 *
 *     synapse_admin:
 *         resource: '@SynapseBundle/config/routes/admin.php'
 *         prefix: /ia
 */
return static function (RoutingConfigurator $routes): void {
    $routes->add('synapse_admin', '/')
        ->controller([AdminController::class, 'overview'])
        ->methods(['GET']);

    $routes->add('synapse_admin_calls', '/appels')
        ->controller([AdminController::class, 'calls'])
        ->methods(['GET']);

    $routes->add('synapse_admin_erase_traces', '/appels/traces/effacer')
        ->controller([AdminController::class, 'eraseTraces'])
        ->methods(['POST']);

    $routes->add('synapse_admin_call', '/appels/{id}')
        ->controller([AdminController::class, 'call'])
        ->methods(['GET'])
        ->requirements(['id' => '[0-9a-f-]{36}']);

    $routes->add('synapse_admin_spending', '/depenses')
        ->controller([AdminController::class, 'spending'])
        ->methods(['GET']);

    $routes->add('synapse_admin_tools', '/outils')
        ->controller([AdminController::class, 'settings'])
        ->defaults(['section' => 'features'])
        ->methods(['GET']);

    $routes->add('synapse_admin_settings', '/reglages')
        ->controller([AdminController::class, 'settings'])
        ->defaults(['section' => 'models'])
        ->methods(['GET', 'POST']);

    $routes->add('synapse_admin_tasks', '/taches')
        ->controller([AdminController::class, 'tasks'])
        ->methods(['GET']);

    $routes->add('synapse_admin_map', '/carte')
        ->controller([AdminController::class, 'map'])
        ->methods(['GET']);

    $routes->add('synapse_admin_model_retry', '/reglages/reessayer')
        ->controller([AdminController::class, 'retryModel'])
        ->methods(['POST']);

    $routes->add('synapse_admin_task_stop', '/taches/{id}/arret')
        ->controller([AdminController::class, 'stopTask'])
        ->methods(['POST'])
        ->requirements(['id' => '[0-9a-f-]{36}']);

    $routes->add('synapse_admin_prompt', '/taches/consignes/{name}')
        ->controller([AdminController::class, 'prompt'])
        ->methods(['GET', 'POST'])
        ->requirements(['name' => '[a-z0-9][a-z0-9._-]*']);

    $routes->add('synapse_admin_catalog', '/reglages/catalogue')
        ->controller([AdminController::class, 'catalog'])
        ->methods(['GET']);

    $routes->add('synapse_admin_catalog_toggle', '/reglages/catalogue/bascule')
        ->controller([AdminController::class, 'catalogToggle'])
        ->methods(['POST']);

    $routes->add('synapse_admin_limits', '/reglages/limites')
        ->controller([AdminController::class, 'settings'])
        ->defaults(['section' => 'limits'])
        ->methods(['GET', 'POST']);

    $routes->add('synapse_admin_features', '/reglages/fonctions')
        ->controller([AdminController::class, 'settings'])
        ->defaults(['section' => 'features'])
        ->methods(['GET', 'POST']);

    $routes->add('synapse_admin_document', '/reglages/document')
        ->controller([AdminController::class, 'document'])
        ->methods(['GET', 'POST']);

    $routes->add('synapse_admin_probe', '/reglages/essai')
        ->controller([AdminController::class, 'probe'])
        ->methods(['POST']);

    $routes->add('synapse_admin_versions', '/reglages/versions')
        ->controller([AdminController::class, 'versions'])
        ->methods(['GET']);

    $routes->add('synapse_admin_version', '/reglages/versions/{id}')
        ->controller([AdminController::class, 'version'])
        ->methods(['GET', 'POST'])
        ->requirements(['id' => '[0-9a-f-]{36}']);
};
