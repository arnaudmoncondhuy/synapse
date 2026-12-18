<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Synapse\Helper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * L'outil delegate demande au moins un aide : un outil qui ne pourrait rien confier arrête
 * l'application.
 */
final class RefuseDelegateWithoutHelpersPass implements CompilerPassInterface
{
    public const string TOOL = 'synapse.tool.delegate';

    public function __construct(
        private readonly string $tag,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::TOOL)) {
            return;
        }

        $helpers = array_keys($container->findTaggedServiceIds($this->tag));

        if ([] === $helpers) {
            throw new InvalidConfigurationException('L\'outil commun delegate confie des sous-tâches à des aides : l\'application doit en déclarer au moins un (un service qui implémente Helper).');
        }

        foreach ($helpers as $id) {
            $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());

            if (!\is_string($class) || !is_subclass_of($class, Helper::class)) {
                throw new InvalidConfigurationException(\sprintf('Le service %s est rangé parmi les aides sans implémenter Helper.', $id));
            }
        }
    }
}
