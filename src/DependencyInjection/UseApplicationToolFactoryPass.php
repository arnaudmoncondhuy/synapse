<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Les outils se décrivent au modèle par la fabrique de l'application (`ai.tool_factory`, celle que
 * range `symfony/ai-bundle`) quand elle en a une : elle seule connaît ses fournisseurs de schéma,
 * que nomme `#[Schema(provider: …)]`. Sans elle, le paquet garde la sienne.
 */
final class UseApplicationToolFactoryPass implements CompilerPassInterface
{
    public const string FACTORY = 'synapse.tool_factory';

    private const string APPLICATION = 'ai.tool_factory';

    public function process(ContainerBuilder $container): void
    {
        if ($container->has(self::APPLICATION)) {
            $container->removeDefinition(self::FACTORY);
            $container->setAlias(self::FACTORY, self::APPLICATION);
        }
    }
}
