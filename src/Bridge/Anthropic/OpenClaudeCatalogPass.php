<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Anthropic;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Ouvre aux modèles Claude récents la plateforme d'Anthropic que déclare le bundle de Symfony AI :
 * sans cela, un modèle que son catalogue ne connaît pas encore serait introuvable avant tout appel.
 */
final class OpenClaudeCatalogPass implements CompilerPassInterface
{
    public const string CATALOG = 'ai.platform.model_catalog.anthropic';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::CATALOG)) {
            return;
        }

        $container->register('synapse.anthropic.model_catalog', ClaudeCatalog::class)
            ->setDecoratedService(self::CATALOG)
            ->setArguments([new Reference('synapse.anthropic.model_catalog.inner')]);
    }
}
