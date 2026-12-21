<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * La fonction « Les réveils » ne se règle à l'écran que dans une application qui déclare au moins
 * un réveil, simple ou à deux étages.
 */
final class OfferWakesPass implements CompilerPassInterface
{
    public function __construct(
        private readonly string $tag,
        private readonly ?string $twoStageTag = null,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(Features::class) || [] !== $container->findTaggedServiceIds($this->tag) || (null !== $this->twoStageTag && [] !== $container->findTaggedServiceIds($this->twoStageTag))) {
            return;
        }

        $features = $container->getDefinition(Features::class);
        $offered = $features->getArgument(2);

        if (\is_array($offered)) {
            $features->replaceArgument(2, array_values(array_filter($offered, static fn (mixed $feature): bool => Feature::Wakes !== $feature)));
        }
    }
}
