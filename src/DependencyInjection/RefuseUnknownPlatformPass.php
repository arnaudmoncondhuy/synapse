<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * Refuse de monter une application qui déclare une plateforme qu'aucun service ne fournit : le
 * premier appel d'un modèle qui y passe échouerait, et seulement le jour où il partirait.
 */
final class RefuseUnknownPlatformPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('synapse.platforms')) {
            return;
        }

        /** @var list<string> $platforms */
        $platforms = $container->getParameter('synapse.platforms');
        $missing = array_values(array_filter($platforms, static fn (string $id): bool => !$container->has($id)));

        if ([] !== $missing) {
            throw new LogicException(\sprintf('Ces plateformes sont déclarées sous synapse.platforms, mais aucun service ne les fournit : %s. Les déclarer, par exemple dans la configuration de Symfony AI (ai.platform), ou corriger leur nom.', implode(', ', $missing)));
        }
    }
}
