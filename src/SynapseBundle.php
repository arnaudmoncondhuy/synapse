<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

use ArnaudMoncondhuy\Synapse\DependencyInjection\AgentServices;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseMissingGatePass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseMissingNoteStorePass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseMissingThreadStorePass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RegisterAgentToolsPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RegisterRunQueuePass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RegisterToolPermissionsPass;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Messenger\MessageBusInterface;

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
     * @param array{tool_result_limit: int, lease_seconds: int, skills: array<string, array{file: string, summary: string}>, thinking_dialects: list<string>, tiers: array<string, array{platform: string, model: string, options: array<string, mixed>, thinking: ?string, summarize_above: int, price: array{input: float, cached: ?float, output: float}}>, agents: array<string, array{instructions: string, tier: string, tools: list<string>, skills: list<string>, memory?: array{per: string, notebook: ?string}, briefing: ?string, thinking: ?string, purpose: ?string, delegates_to: list<string>, acts_as: ?string, daily_ceiling?: array{runs: int, cost: float}, approval?: array{for: string, hours: ?int}, ceiling: array{cost: float, steps: int, minutes: int}}>} $config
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

        // La file et la commande de reprise se montent quand leurs composants sont installés.
        if (interface_exists(MessageBusInterface::class)) {
            $container->import('../config/messenger.php');
        }

        if (class_exists(Command::class)) {
            $container->import('../config/console.php');
        }

        AgentServices::register($builder, $config['tiers'], $config['agents'], $config['tool_result_limit'], $config['lease_seconds'], $config['skills'], $config['thinking_dialects']);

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
        $container->addCompilerPass(new RefuseMissingNoteStorePass());
        $container->addCompilerPass(new RefuseMissingGatePass());
        $container->addCompilerPass(new RegisterRunQueuePass());
    }
}
