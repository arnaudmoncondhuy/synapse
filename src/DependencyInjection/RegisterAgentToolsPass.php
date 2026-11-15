<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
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

        $this->refuseToolsWithoutEffect($container, $agents, $services);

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

    /**
     * Refuse un outil offert à un agent sans avoir dit son effet.
     *
     * Le moteur en a besoin pour savoir quoi rejouer après une coupure et quoi faire approuver :
     * une valeur par défaut déciderait à la place de celui qui a écrit l'outil.
     *
     * @param array<string, list<string>> $agents
     * @param array<string, string>       $services le service de chaque outil, par nom d'outil
     */
    private function refuseToolsWithoutEffect(ContainerBuilder $container, array $agents, array $services): void
    {
        $faults = [];

        foreach (array_unique(array_merge(...array_values($agents))) as $name) {
            if (!isset($services[$name])) {
                continue;
            }

            $class = $container->getParameterBag()->resolveValue($container->getDefinition($services[$name])->getClass() ?? $services[$name]);
            if (!\is_string($class) || !class_exists($class)) {
                continue;
            }

            foreach ((new \ReflectionClass($class))->getAttributes(AsTool::class) as $attribute) {
                $tool = $attribute->newInstance();
                if ($tool->name !== $name) {
                    continue;
                }

                if (null === $tool->effectHints->readOnlyHint) {
                    $faults[] = \sprintf('« %s » (%s) ne dit pas s\'il lit ou s\'il écrit : poser readOnlyHint', $name, $class);
                } elseif (false === $tool->effectHints->readOnlyHint && null === $tool->effectHints->destructiveHint) {
                    $faults[] = \sprintf('« %s » (%s) écrit sans dire si son geste se rattrape : poser destructiveHint', $name, $class);
                }
            }
        }

        if ([] !== $faults) {
            throw new LogicException(\sprintf("Ces outils ne disent pas leur effet :\n  - %s\nLe déclarer dans #[AsTool(..., effectHints: new ToolEffectHints(...))].", implode("\n  - ", $faults)));
        }
    }
}
