<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Empêche l'application de démarrer quand elle place ses outils et qu'un outil n'est placé nulle
 * part, ou qu'un nom placé n'est celui d'aucun outil : un outil oublié ne disparaît pas en
 * silence, et une faute de frappe ne passe pas pour un placement.
 */
final class RefuseUnplacedToolsPass implements CompilerPassInterface
{
    public const string PARAMETER = 'synapse.tool_places';

    public function __construct(
        private readonly string $tag,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        $places = $container->hasParameter(self::PARAMETER) ? $container->getParameter(self::PARAMETER) : [];

        if (!\is_array($places) || [] === $places) {
            return;
        }

        $tools = [];

        foreach (array_keys($container->findTaggedServiceIds($this->tag)) as $id) {
            $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());
            $reflection = \is_string($class) ? $container->getReflectionClass($class, false) : null;

            foreach ($reflection?->getAttributes(AsTool::class) ?? [] as $attribute) {
                $tools[] = $attribute->newInstance()->name;
            }
        }

        $faults = [];

        foreach ($tools as $tool) {
            if ([] === ($places[$tool] ?? [])) {
                $faults[] = \sprintf('L\'outil %s n\'est placé nulle part.', $tool);
            }
        }

        foreach (array_keys($places) as $tool) {
            if (!\in_array($tool, $tools, true)) {
                $faults[] = \sprintf('« %s » est placé, mais aucun outil ne porte ce nom.', $tool);
            }
        }

        if ([] !== $faults) {
            throw new InvalidConfigurationException("Le placement des outils sous synapse.tool_places est incomplet :\n  - ".implode("\n  - ", $faults));
        }
    }
}
