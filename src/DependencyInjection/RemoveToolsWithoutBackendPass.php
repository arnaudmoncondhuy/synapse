<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Retire un outil du paquet dont l'application ne fournit pas l'appui : pas de créneaux sans
 * agenda, pas d'image sans endroit où la ranger. Un outil qui ne peut pas marcher n'est pas montré
 * au modèle.
 */
final class RemoveToolsWithoutBackendPass implements CompilerPassInterface
{
    /**
     * @param array<string, list<string>> $needs pour chaque service d'outil, les services sans lesquels il ne marche pas
     */
    public function __construct(
        private readonly array $needs,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        foreach ($this->needs as $tool => $services) {
            foreach ($services as $service) {
                if ($container->hasDefinition($tool) && !$container->has($service)) {
                    $container->removeDefinition($tool);
                }
            }
        }
    }
}
