<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Empêche l'application de démarrer quand un outil commun qu'elle propose n'a pas son appui : pas
 * de créneaux sans agenda, pas d'image sans endroit où la ranger. Un outil demandé qui ne pourrait
 * pas marcher ne disparaît pas en silence.
 */
final class RefuseToolsWithoutBackendPass implements CompilerPassInterface
{
    /**
     * @param array<string, list<string>> $needs pour chaque service d'outil, nommé « synapse.tool. » suivi du nom de l'outil, les services sans lesquels il ne marche pas
     */
    public function __construct(
        private readonly array $needs,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        $missing = [];

        foreach ($this->needs as $tool => $services) {
            foreach ($services as $service) {
                if ($container->hasDefinition($tool) && !$container->has($service)) {
                    $missing[] = \sprintf('%s demande un service %s, que l\'application ne fournit pas.', substr($tool, \strlen('synapse.tool.')), $service);
                }
            }
        }

        if ([] !== $missing) {
            throw new InvalidConfigurationException("Un outil commun demandé sous synapse.common_tools n'a pas ce qu'il lui faut :\n  - ".implode("\n  - ", $missing));
        }
    }
}
