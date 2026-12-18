<?php

declare(strict_types=1);

use ArnaudMoncondhuy\Synapse\Bridge\Oauth\MetadataController;
use ArnaudMoncondhuy\Synapse\Bridge\Oauth\RegistrationController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Les adresses de découverte et d'inscription du serveur OAuth. Elles se branchent SANS préfixe :
 * les documents de découverte doivent rester à la racine du domaine.
 *
 *     synapse_oauth:
 *         resource: '@SynapseBundle/config/routes/oauth.php'
 */
return static function (RoutingConfigurator $routes): void {
    $routes->add('synapse_oauth_server', '/.well-known/oauth-authorization-server')
        ->controller([MetadataController::class, 'authorizationServer'])
        ->methods(['GET']);

    $routes->add('synapse_oauth_resource', '/.well-known/oauth-protected-resource{path}')
        ->controller([MetadataController::class, 'protectedResource'])
        ->requirements(['path' => '(/.*)?'])
        ->defaults(['path' => ''])
        ->methods(['GET']);

    $routes->add('synapse_oauth_register', '/oauth/register')
        ->controller([RegistrationController::class, 'register'])
        ->methods(['POST']);
};
