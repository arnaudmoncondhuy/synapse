<?php

declare(strict_types=1);

use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;

/*
 * Ce qu'une application déclare : ses crans de modèle, et ses agents.
 *
 * Rien n'a de valeur de repli là où un oubli coûterait : un cran sans prix, un agent sans
 * plafond ou sans consigne arrêtent la compilation.
 */
return static function (DefinitionConfigurator $definition): void {
    $definition->rootNode()
        ->children()
            ->arrayNode('tiers')
                ->info('Les crans : un niveau de modèle, que la configuration relie à un modèle réel et à son prix.')
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->children()
                        ->stringNode('platform')
                            ->info('Le service de la plateforme Symfony AI qui sert ce modèle.')
                            ->defaultValue(PlatformInterface::class)
                            ->cannotBeEmpty()
                        ->end()
                        ->stringNode('model')
                            ->info('Le nom du modèle, tel que la plateforme le connaît.')
                            ->isRequired()
                            ->cannotBeEmpty()
                        ->end()
                        ->variableNode('options')
                            ->info('Les réglages propres au fournisseur, passés tels quels à chaque appel.')
                            ->defaultValue([])
                        ->end()
                        ->arrayNode('price')
                            ->info('Le prix du modèle, en dollars par million de tokens.')
                            ->isRequired()
                            ->children()
                                ->floatNode('input')->info('Ce qui est envoyé, hors cache.')->isRequired()->min(0)->end()
                                ->floatNode('cached')->info('Ce qui est servi par le cache du fournisseur. Le prix d\'envoi, à défaut.')->defaultNull()->min(0)->end()
                                ->floatNode('output')->info('Ce que le modèle écrit, réflexion comprise.')->isRequired()->min(0)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('agents')
                ->info('Les agents : une consigne, des outils, un cran et des plafonds.')
                ->useAttributeAsKey('name')
                ->arrayPrototype()
                    ->children()
                        ->stringNode('instructions')
                            ->info('Le fichier de la consigne, depuis la racine du projet.')
                            ->isRequired()
                            ->cannotBeEmpty()
                        ->end()
                        ->stringNode('tier')
                            ->info('Le cran de l\'agent, parmi ceux déclarés sous « tiers ».')
                            ->isRequired()
                            ->cannotBeEmpty()
                        ->end()
                        ->arrayNode('tools')
                            ->info('Les outils que l\'agent peut appeler, par leur nom.')
                            ->scalarPrototype()->end()
                        ->end()
                        ->arrayNode('ceiling')
                            ->info('Ce qu\'un travail de cet agent peut dépenser avant de s\'arrêter.')
                            ->isRequired()
                            ->children()
                                ->floatNode('cost')->info('Le coût, en dollars.')->isRequired()->end()
                                ->integerNode('steps')->info('Le nombre d\'appels au modèle.')->isRequired()->min(1)->end()
                                ->integerNode('minutes')->info('La durée, en minutes.')->isRequired()->min(1)->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $ceiling): bool => $ceiling['cost'] <= 0)
                                ->thenInvalid('Le plafond de coût doit être strictement positif.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ->end();
};
