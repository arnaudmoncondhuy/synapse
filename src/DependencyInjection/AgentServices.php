<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Ceiling;
use ArnaudMoncondhuy\Synapse\Engine\AgentDefinition;
use ArnaudMoncondhuy\Synapse\Engine\Agents;
use ArnaudMoncondhuy\Synapse\Engine\ApprovalRule;
use ArnaudMoncondhuy\Synapse\Engine\ApprovalScope;
use ArnaudMoncondhuy\Synapse\Engine\DailyCeiling;
use ArnaudMoncondhuy\Synapse\Engine\Delegation;
use ArnaudMoncondhuy\Synapse\Engine\Memory;
use ArnaudMoncondhuy\Synapse\Engine\MemoryScope;
use ArnaudMoncondhuy\Synapse\Engine\NamedToolbox;
use ArnaudMoncondhuy\Synapse\Engine\Price;
use ArnaudMoncondhuy\Synapse\Engine\Skills;
use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use ArnaudMoncondhuy\Synapse\NoteStore;
use ArnaudMoncondhuy\Synapse\Thinking;
use ArnaudMoncondhuy\Synapse\ThinkingDialect;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Change les agents déclarés en services, et refuse ceux qui ne tiennent pas debout.
 *
 * Toutes les fautes sont dites d'un coup, chacune avec son remède.
 */
final class AgentServices
{
    /**
     * Le paramètre où chaque agent laisse les noms de ses outils, que {@see RegisterAgentToolsPass}
     * relie aux services une fois ceux-ci tous connus.
     */
    public const string TOOLS_PARAMETER = 'synapse.agent_tools';

    /**
     * Le paramètre où sont nommés les agents qui ont dit leur règle d'accord, pour que
     * {@see RegisterAgentToolsPass} refuse celui qui écrit sans l'avoir dite.
     */
    public const string APPROVALS_PARAMETER = 'synapse.agent_approvals';

    /**
     * Le paramètre où sont nommés les agents qui tiennent des notes, pour que
     * {@see RefuseMissingNoteStorePass} refuse une application qui n'a nulle part où les ranger.
     */
    public const string MEMORY_PARAMETER = 'synapse.agents_with_memory';

    /**
     * Le paramètre où le moteur nomme les classes qui disent un niveau de réflexion aux familles de
     * modèles qu'il connaît.
     */
    public const string DIALECTS_PARAMETER = 'synapse.thinking_dialects';

    /**
     * @param array<string, array{platform: string, model: string, options: array<string, mixed>, thinking: ?string, summarize_above: int, price: array{input: float, cached: ?float, output: float}}>                                                                                                                                                                                                                    $tiers
     * @param int                                                                                                                                                                                                                                                                                                                                                                                                         $toolResultLimit la taille au-delà de laquelle un résultat d'outil est coupé
     * @param array<string, array{file: string, summary: string}>                                                                                                                                                                                                                                                                                                                                                         $skills          les fiches de méthode, par nom
     * @param list<string>                                                                                                                                                                                                                                                                                                                                                                                                $dialects        les classes qui disent un niveau de réflexion à une famille de modèles, en plus de celles du moteur
     * @param array<string, array{instructions: string, tier: string, tools: list<string>, skills: list<string>, memory?: array{per: string, notebook: ?string}, briefing: ?string, thinking: ?string, purpose: ?string, delegates_to: list<string>, acts_as: ?string, daily_ceiling?: array{runs: int, cost: float}, approval?: array{for: string, hours: ?int}, ceiling: array{cost: float, steps: int, minutes: int}}> $agents
     */
    public static function register(ContainerBuilder $container, array $tiers, array $agents, int $toolResultLimit, int $leaseSeconds, array $skills = [], array $dialects = []): void
    {
        $container->getDefinition(Synapse::class)->setArgument(4, $toolResultLimit)->setArgument(5, $leaseSeconds);

        $projectDir = $container->getParameter('kernel.project_dir');
        \assert(\is_string($projectDir));

        // Les dialectes de l'application passent devant ceux que le moteur connaît déjà.
        $builtin = $container->hasParameter(self::DIALECTS_PARAMETER) ? $container->getParameter(self::DIALECTS_PARAMETER) : [];
        $known = [...$dialects, ...array_values(array_filter(\is_array($builtin) ? $builtin : [], \is_string(...)))];

        $faults = [];
        $definitions = [];
        $tools = [];
        $approvals = [];
        $remembering = [];

        foreach ($agents as $name => $agent) {
            $tier = $tiers[$agent['tier']] ?? null;
            if (null === $tier) {
                $faults[] = \sprintf('l\'agent « %s » nomme le cran « %s », qui n\'existe pas (crans déclarés : %s)', $name, $agent['tier'], [] === $tiers ? 'aucun' : implode(', ', array_keys($tiers)));

                continue;
            }

            $instructions = str_starts_with($agent['instructions'], '/') ? $agent['instructions'] : $projectDir.'/'.$agent['instructions'];
            if (!is_file($instructions)) {
                $faults[] = \sprintf('l\'agent « %s » n\'a pas de consigne : le fichier « %s » n\'existe pas', $name, $agent['instructions']);

                continue;
            }

            if (null !== $agent['acts_as'] && !isset($agent['daily_ceiling'])) {
                $faults[] = \sprintf('l\'agent « %s » agit seul sous le compte « %s » sans plafond du jour : déclarer « daily_ceiling »', $name, $agent['acts_as']);

                continue;
            }

            $opened = [];
            foreach ($agent['skills'] as $skill) {
                $file = $skills[$skill]['file'] ?? null;
                $path = null === $file || str_starts_with($file, '/') ? $file : $projectDir.'/'.$file;

                if (null === $path) {
                    $faults[] = \sprintf('l\'agent « %s » nomme la fiche « %s », qui n\'existe pas (fiches déclarées : %s)', $name, $skill, [] === $skills ? 'aucune' : implode(', ', array_keys($skills)));
                } elseif (!is_file($path)) {
                    $faults[] = \sprintf('la fiche « %s » de l\'agent « %s » n\'a pas de texte : le fichier « %s » n\'existe pas', $skill, $name, $file);
                } else {
                    $opened[$skill] = ['summary' => $skills[$skill]['summary'], 'path' => $path];
                }
            }

            if (\count($opened) !== \count($agent['skills'])) {
                continue;
            }

            $delegates = [];
            foreach ($agent['delegates_to'] as $delegate) {
                $target = $agents[$delegate] ?? null;

                if (null === $target || $delegate === $name) {
                    $faults[] = \sprintf('l\'agent « %s » délègue à « %s », qui %s', $name, $delegate, null === $target ? 'n\'existe pas' : 'est lui-même');
                } elseif (null === $target['purpose'] || '' === trim($target['purpose'])) {
                    $faults[] = \sprintf('l\'agent « %s » délègue à « %s », qui ne dit pas ce qu\'il fait : déclarer « purpose » sur « %s »', $name, $delegate, $delegate);
                } elseif (ApprovalScope::Nothing->value !== ($target['approval']['for'] ?? ApprovalScope::Nothing->value)) {
                    $faults[] = \sprintf('l\'agent « %s » délègue à « %s », dont des gestes attendent une personne : un travail confié ne fait rien attendre', $name, $delegate);
                } else {
                    $delegates[$delegate] = trim($target['purpose']);
                }
            }

            if (\count($delegates) !== \count($agent['delegates_to'])) {
                continue;
            }

            $options = $tier['options'];
            $thinking = $agent['thinking'] ?? $tier['thinking'];
            if (null !== $thinking) {
                $dialect = self::dialectFor($tier['model'], $known);

                if (null === $dialect) {
                    $faults[] = \sprintf('l\'agent « %s » demande un niveau de réflexion que le moteur ne sait pas dire au modèle « %s » : retirer « thinking », ou déclarer la classe qui le traduit sous « synapse.thinking_dialects »', $name, $tier['model']);

                    continue;
                }

                $options = array_replace_recursive($options, $dialect::optionsFor(Thinking::from($thinking)));
            }

            $approval = $agent['approval'] ?? null;
            if (null !== $approval && ApprovalScope::Nothing->value !== $approval['for'] && null === $approval['hours']) {
                $faults[] = \sprintf('l\'agent « %s » fait attendre des gestes sans dire combien de temps : déclarer « approval.hours »', $name);

                continue;
            }

            if (null !== $approval) {
                $approvals[] = $name;
            }

            $toolbox = 'synapse.toolbox.'.$name;
            $container->setDefinition($toolbox, new Definition(Toolbox::class, [[]]));
            $tools[$name] = $agent['tools'];

            $container->setDefinition('synapse.agent.'.$name, new Definition(AgentDefinition::class, [
                $name,
                $instructions,
                new Reference($tier['platform']),
                $tier['model'],
                $options,
                new Definition(Price::class, [$tier['price']['input'], $tier['price']['cached'] ?? $tier['price']['input'], $tier['price']['output']]),
                new Definition(Ceiling::class, [(int) round($agent['ceiling']['cost'] * 1_000_000), $agent['ceiling']['steps'], $agent['ceiling']['minutes'] * 60]),
                new Definition(NamedToolbox::class, [new Reference($toolbox), $agent['tools']]),
                null === $agent['acts_as'] ? null : (new Definition(Actor::class, [$agent['acts_as']]))->setFactory([Actor::class, 'service']),
                isset($agent['daily_ceiling']) ? new Definition(DailyCeiling::class, [$agent['daily_ceiling']['runs'], (int) round($agent['daily_ceiling']['cost'] * 1_000_000)]) : null,
                new Definition(ApprovalRule::class, [
                    (new Definition(ApprovalScope::class, [$approval['for'] ?? ApprovalScope::Nothing->value]))->setFactory([ApprovalScope::class, 'from']),
                    ($approval['hours'] ?? 0) * 3600,
                ]),
                $tier['summarize_above'],
                [],
                new Definition(Skills::class, [$opened]),
                isset($agent['memory']) ? new Definition(Memory::class, [
                    new Reference(NoteStore::class),
                    (new Definition(MemoryScope::class, [$agent['memory']['per']]))->setFactory([MemoryScope::class, 'from']),
                    $agent['memory']['notebook'] ?? $name,
                ]) : null,
                null === $agent['briefing'] ? null : new Reference($agent['briefing']),
                new Definition(Delegation::class, [$delegates]),
                null === $thinking ? null : (new Definition(Thinking::class, [$thinking]))->setFactory([Thinking::class, 'from']),
            ]));
            if (isset($agent['memory'])) {
                $remembering[] = $name;
            }

            $definitions[$name] = new Reference('synapse.agent.'.$name);
        }

        if ([] !== $faults) {
            throw new LogicException(\sprintf("Ces agents ne peuvent pas être montés :\n  - %s\nCorriger la configuration « synapse.agents ».", implode("\n  - ", $faults)));
        }

        $container->setParameter(self::TOOLS_PARAMETER, $tools);
        $container->setParameter(self::APPROVALS_PARAMETER, $approvals);
        $container->setParameter(self::MEMORY_PARAMETER, $remembering);
        $container->getDefinition(Agents::class)->setArgument(0, ServiceLocatorTagPass::register($container, $definitions));
    }

    /**
     * La classe qui sait dire un niveau de réflexion à ce modèle, la première de la liste qui le peut.
     *
     * @param list<string> $declared
     *
     * @return ?class-string<ThinkingDialect>
     */
    private static function dialectFor(string $model, array $declared): ?string
    {
        foreach ($declared as $dialect) {
            if (!is_a($dialect, ThinkingDialect::class, true)) {
                throw new LogicException(\sprintf('« %s », déclarée sous « synapse.thinking_dialects », ne tient pas le contrat « %s ».', $dialect, ThinkingDialect::class));
            }

            if ($dialect::speaksTo($model)) {
                return $dialect;
            }
        }

        return null;
    }
}
