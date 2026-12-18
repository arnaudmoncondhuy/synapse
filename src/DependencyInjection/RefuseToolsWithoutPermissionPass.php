<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Empêche l'application de démarrer quand un outil ne dit pas qui peut s'en servir, ni par
 * l'attribut {@see ToolPermission} de sa classe, ni sous `synapse.tool_permissions`. Ne vaut que
 * pour les droits que tient le paquet : une application qui branche son propre service de droits
 * les vérifie elle-même.
 */
final class RefuseToolsWithoutPermissionPass implements CompilerPassInterface
{
    /** Le paramètre qui porte `synapse.tool_permissions`, posé seulement quand le paquet tient les droits. */
    public const string PARAMETER = 'synapse.checked_tool_permissions';

    public function __construct(
        private readonly string $tag,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER)) {
            return;
        }

        $byName = $container->getParameter(self::PARAMETER);
        $byName = \is_array($byName) ? $byName : [];
        $faults = [];

        foreach (array_keys($container->findTaggedServiceIds($this->tag)) as $id) {
            $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());
            $reflection = \is_string($class) ? $container->getReflectionClass($class, false) : null;

            if (null === $reflection || [] !== $reflection->getAttributes(ToolPermission::class)) {
                continue;
            }

            foreach ($reflection->getAttributes(AsTool::class) as $attribute) {
                $tool = $attribute->newInstance()->name;

                if (!\array_key_exists($tool, $byName)) {
                    $faults[] = \sprintf('L\'outil %s (%s) ne dit pas qui peut s\'en servir : #[ToolPermission(\'ROLE_…\')], ou #[ToolPermission(ToolPermission::ANYONE)] s\'il est ouvert à tous.', $tool, $reflection->getName());
                }
            }
        }

        if ([] !== $faults) {
            throw new InvalidConfigurationException("Un outil sans droit déclaré ne s'ouvre pas tout seul :\n  - ".implode("\n  - ", $faults));
        }
    }
}
