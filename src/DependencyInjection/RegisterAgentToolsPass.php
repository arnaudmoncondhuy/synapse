<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Synapse\DescribesGesture;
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

    /**
     * Le rang, dans la définition d'un agent, de ceux de ses outils qui savent dire leur geste.
     */
    private const int DESCRIBERS_ARGUMENT = 12;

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

        $writers = $this->refuseToolsWithoutEffect($container, $agents, $services);
        $this->refuseWritersWithoutApprovalRule($container, $agents, $writers);

        $faults = [];
        foreach ($agents as $agent => $names) {
            $references = [];
            $describers = [];
            foreach ($names as $name) {
                if (!isset($services[$name])) {
                    $faults[] = \sprintf('l\'agent « %s » nomme l\'outil « %s »', $agent, $name);

                    continue;
                }

                $references[$services[$name]] = new Reference($services[$name]);

                $class = $container->getParameterBag()->resolveValue($container->getDefinition($services[$name])->getClass() ?? $services[$name]);
                if (\is_string($class) && is_a($class, DescribesGesture::class, true)) {
                    $describers[$name] = new Reference($services[$name]);
                }
            }

            $container->getDefinition('synapse.toolbox.'.$agent)->setArgument(0, array_values($references));
            $container->getDefinition('synapse.agent.'.$agent)->setArgument(self::DESCRIBERS_ARGUMENT, $describers);
        }

        if ([] !== $faults) {
            ksort($services);

            throw new LogicException(\sprintf("Ces outils n'existent pas :\n  - %s\nOutils déclarés : %s.\nCorriger le nom, ou déclarer l'outil par #[AsTool].", implode("\n  - ", $faults), [] === $services ? 'aucun' : implode(', ', array_keys($services))));
        }

        $container->getParameterBag()->remove(AgentServices::TOOLS_PARAMETER);
        $container->getParameterBag()->remove(AgentServices::APPROVALS_PARAMETER);
    }

    /**
     * Refuse un agent dont un outil écrit sans qu'il ait dit sa règle d'accord.
     *
     * Agir seul est un choix, que l'agent doit avoir écrit : « approval: { for: nothing } ».
     *
     * @param array<string, list<string>> $agents
     * @param list<string>                $writers les outils qui écrivent
     */
    private function refuseWritersWithoutApprovalRule(ContainerBuilder $container, array $agents, array $writers): void
    {
        /** @var list<string> $declared */
        $declared = $container->getParameter(AgentServices::APPROVALS_PARAMETER);
        $faults = [];

        foreach ($agents as $agent => $names) {
            $written = array_values(array_intersect($names, $writers));

            if ([] !== $written && !\in_array($agent, $declared, true)) {
                $faults[] = \sprintf('l\'agent « %s » a des outils qui écrivent (%s)', $agent, implode(', ', $written));
            }
        }

        if ([] !== $faults) {
            throw new LogicException(\sprintf("Ces agents écrivent sans règle d'accord :\n  - %s\nDéclarer « approval » sur chacun : « for: nothing » s'il agit seul, « for: destructive » ou « for: writes » (avec « hours ») si une personne doit décider.", implode("\n  - ", $faults)));
        }
    }

    /**
     * Refuse un outil offert à un agent sans avoir dit son effet.
     *
     * Le moteur en a besoin pour savoir quoi rejouer après une coupure et quoi faire approuver :
     * une valeur par défaut déciderait à la place de celui qui a écrit l'outil.
     *
     * @param array<string, list<string>> $agents
     * @param array<string, string>       $services le service de chaque outil, par nom d'outil
     *
     * @return list<string> les outils qui écrivent
     */
    private function refuseToolsWithoutEffect(ContainerBuilder $container, array $agents, array $services): array
    {
        $faults = [];
        $writers = [];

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

                if (false === $tool->effectHints->readOnlyHint) {
                    $writers[] = $name;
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

        return $writers;
    }
}
