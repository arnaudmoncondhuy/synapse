<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Authorization\RequiresPermission;
use ArnaudMoncondhuy\Authorization\UseCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Déduit les droits que chaque outil réclame, de ceux que portent les cas d'usage qu'il reçoit.
 *
 * Un droit se déclare une fois, sur le cas d'usage : l'outil n'en redit rien. Les outils sont
 * aussi ajoutés aux portes d'entrée que le bundle d'autorisation examine, pour qu'un outil qui
 * n'appelle aucun cas d'usage arrête la compilation comme le ferait un contrôleur.
 */
final class RegisterToolPermissionsPass implements CompilerPassInterface
{
    /**
     * Le service du juge livré, monté quand l'application a le bundle d'autorisation.
     */
    public const string AUTHORIZATION_GATE = 'synapse.gate.authorization';

    private const string SURFACE_TAGS = 'authorization.surface_tags';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::AUTHORIZATION_GATE)) {
            return;
        }

        $surfaces = $container->hasParameter(self::SURFACE_TAGS) ? $container->getParameter(self::SURFACE_TAGS) : [];
        $surfaces = \is_array($surfaces) ? $surfaces : [];
        if (!\in_array(RegisterAgentToolsPass::TOOL_TAG, $surfaces, true)) {
            $container->setParameter(self::SURFACE_TAGS, [...array_values($surfaces), RegisterAgentToolsPass::TOOL_TAG]);
        }

        $permissions = [];
        foreach ($container->findTaggedServiceIds(RegisterAgentToolsPass::TOOL_TAG) as $id => $tags) {
            $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass() ?? $id);
            if (!\is_string($class) || !class_exists($class)) {
                continue;
            }

            $required = [];
            foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || !is_a($type->getName(), UseCase::class, true)) {
                    continue;
                }

                foreach ((new \ReflectionClass($type->getName()))->getAttributes(RequiresPermission::class) as $attribute) {
                    $permission = $attribute->newInstance()->permission;
                    $required[$permission::class.'::'.$permission->name] = [$permission::class, $permission->name];
                }
            }

            foreach ($tags as $tag) {
                if (isset($tag['name']) && \is_string($tag['name'])) {
                    $permissions[$tag['name']] = array_values($required);
                }
            }
        }

        $container->getDefinition(self::AUTHORIZATION_GATE)->setArgument(3, $permissions);
    }
}
