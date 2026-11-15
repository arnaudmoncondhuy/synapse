<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

use ArnaudMoncondhuy\Synapse\DependencyInjection\AgentServices;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseMissingGatePass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseMissingThreadStorePass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RegisterAgentToolsPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RegisterToolPermissionsPass;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Le point de montage du moteur dans une application.
 *
 * La classe reste à la racine de `src/` : c'est de là qu'`AbstractBundle::getPath()` calcule
 * le chemin de `config/`.
 */
final class SynapseBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->import('../config/definition.php');
    }

    /**
     * @param array{tool_result_limit: int, tiers: array<string, array{platform: string, model: string, options: array<string, mixed>, price: array{input: float, cached: ?float, output: float}}>, agents: array<string, array{instructions: string, tier: string, tools: list<string>, ceiling: array{cost: float, steps: int, minutes: int}}>} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('../config/services.php');

        // Le magasin en base se monte seul quand l'application a Doctrine.
        $bundles = $builder->getParameter('kernel.bundles');
        if (\is_array($bundles) && isset($bundles['DoctrineBundle'])) {
            $container->import('../config/doctrine.php');
        }

        // Le juge des droits se monte seul quand l'application a le bundle d'autorisation.
        if (\is_array($bundles) && isset($bundles['AuthorizationBundle'])) {
            $container->import('../config/authorization.php');
        }

        AgentServices::register($builder, $config['tiers'], $config['agents'], $config['tool_result_limit']);

        $builder->registerAttributeForAutoconfiguration(AsTool::class, static function (ChildDefinition $definition, AsTool $tool): void {
            $definition->addTag(RegisterAgentToolsPass::TOOL_TAG, ['name' => $tool->name]);
        });
    }

    public function build(ContainerBuilder $container): void
    {
        // Avant les passes du bundle d'autorisation, qui examinent les outils comme des portes d'entrée.
        $container->addCompilerPass(new RegisterToolPermissionsPass(), priority: 10);
        $container->addCompilerPass(new RegisterAgentToolsPass());
        $container->addCompilerPass(new RefuseMissingThreadStorePass());
        $container->addCompilerPass(new RefuseMissingGatePass());
    }
}
