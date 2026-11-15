<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Relie chaque agent aux outils qu'il nomme, et refuse un nom qui ne désigne rien.
 *
 * Un agent ne reçoit que les outils de sa liste : il n'y a pas de « tous » implicite.
 */
final class RegisterAgentToolsPass implements CompilerPassInterface
{
    /**
     * L'étiquette que porte un service pour chacun des outils qu'il déclare, avec le nom de l'outil.
     */
    public const string TOOL_TAG = 'synapse.tool';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(AgentServices::TOOLS_PARAMETER)) {
            return;
        }

        /** @var array<string, list<string>> $agents */
        $agents = $container->getParameter(AgentServices::TOOLS_PARAMETER);

        $services = [];
        foreach ($container->findTaggedServiceIds(self::TOOL_TAG) as $id => $tags) {
            foreach ($tags as $tag) {
                if (isset($tag['name']) && \is_string($tag['name'])) {
                    $services[$tag['name']] = $id;
                }
            }
        }

        $faults = [];
        foreach ($agents as $agent => $names) {
            $references = [];
            foreach ($names as $name) {
                if (!isset($services[$name])) {
                    $faults[] = \sprintf('l\'agent « %s » nomme l\'outil « %s »', $agent, $name);

                    continue;
                }

                $references[$services[$name]] = new Reference($services[$name]);
            }

            $container->getDefinition('synapse.toolbox.'.$agent)->setArgument(0, array_values($references));
        }

        if ([] !== $faults) {
            ksort($services);

            throw new LogicException(\sprintf("Ces outils n'existent pas :\n  - %s\nOutils déclarés : %s.\nCorriger le nom, ou déclarer l'outil par #[AsTool].", implode("\n  - ", $faults), [] === $services ? 'aucun' : implode(', ', array_keys($services))));
        }

        $container->getParameterBag()->remove(AgentServices::TOOLS_PARAMETER);
    }
}
