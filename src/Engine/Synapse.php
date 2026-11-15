<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\ActorRequired;
use ArnaudMoncondhuy\Synapse\DailyCeilingReached;
use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\Gate;
use ArnaudMoncondhuy\Synapse\LeaseLost;
use ArnaudMoncondhuy\Synapse\NothingToResume;
use ArnaudMoncondhuy\Synapse\Progress;
use ArnaudMoncondhuy\Synapse\ProgressKind;
use ArnaudMoncondhuy\Synapse\Run;
use ArnaudMoncondhuy\Synapse\RunAlreadyStarted;
use ArnaudMoncondhuy\Synapse\RunFinished;
use ArnaudMoncondhuy\Synapse\RunQueue;
use ArnaudMoncondhuy\Synapse\Thread;
use ArnaudMoncondhuy\Synapse\ThreadIsBusy;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use ArnaudMoncondhuy\Synapse\UnknownActor;
use ArnaudMoncondhuy\Synapse\UnknownRun;
use ArnaudMoncondhuy\Synapse\UnknownThread;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\AI\Agent\Exception\ExceptionInterface as AgentException;
use Symfony\AI\Agent\Toolbox\Exception\ExceptionInterface as ToolboxException;
use Symfony\AI\Agent\Toolbox\Exception\InvalidToolCallArgumentsException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\AI\Platform\Exception\RetryableExceptionInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as TransportException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Le moteur : il lance des travaux et les fait avancer, pas à pas.
 *
 * Un pas est un appel au modèle, suivi des outils qu'il demande. Tout est écrit dans le fil
 * avant et après chaque geste : la réponse du modèle avant que ses outils ne partent, chaque
 * outil « parti » puis « rendu ». Le travail ne garde aucun état en mémoire : à chaque tour, il
 * relit le fil et en déduit ce qui reste à faire. Un travail dont le programme a disparu se
 * reprend donc en le menant de nouveau, par ce programme ou par un autre.
 */
final readonly class Synapse
{
    /**
     * Les attentes, en secondes, avant de redemander au fournisseur après une panne passagère.
     */
    private const array RETRY_DELAYS = [2, 6];

    /**
     * Combien de fois un travail peut être pris en charge avant d'être déclaré en panne : un
     * travail qui fait tomber son programme à chaque reprise ne doit pas tourner sans fin.
     */
    private const int MAX_CLAIMS = 5;

    /**
     * @param int $toolResultLimit la taille au-delà de laquelle le résultat d'un outil est coupé
     * @param int $leaseSeconds    la durée du bail d'un travail en cours, prolongé à chaque pas ; passé ce
     *                             délai sans nouvelle, un autre programme peut le reprendre
     */
    public function __construct(
        private ThreadStore $store,
        private Agents $agents,
        private Gate $gate,
        private ClockInterface $clock,
        private int $toolResultLimit = 24000,
        private int $leaseSeconds = 300,
        private ?RunQueue $queue = null,
        private ?EventDispatcherInterface $events = null,
        private Transcript $transcript = new Transcript(),
        private ToolResultConverter $toolResults = new ToolResultConverter(),
    ) {
    }

    /**
     * Pose une demande sur un fil et crée le travail qui y répondra, sans le faire avancer.
     *
     * @param ?Actor  $actor    au nom de qui le travail agira ; le compte de service de l'agent, à défaut
     * @param ?string $threadId le fil à poursuivre, ou rien pour en ouvrir un
     * @param ?string $subject  ce sur quoi porte un fil qu'on ouvre, au choix de l'application
     * @param ?string $owner    à qui appartient un fil qu'on ouvre, au choix de l'application
     * @param ?string $key      ce qui identifie l'événement déclencheur : reçu deux fois sous la même clé,
     *                          il ne lance qu'un travail, et c'est ce travail qui est rendu
     *
     * @throws ActorRequired       quand ni l'appel ni l'agent ne disent au nom de qui agir
     * @throws DailyCeilingReached quand l'agent a atteint son plafond du jour
     * @throws UnknownThread       quand le fil nommé n'existe pas
     * @throws ThreadIsBusy        quand le dernier travail du fil n'est pas fini
     */
    public function start(string $agent, string $input, ?Actor $actor = null, ?string $threadId = null, ?string $subject = null, ?string $owner = null, ?string $key = null): Run
    {
        $definition = $this->agents->get($agent);
        $actor ??= $definition->actsAs ?? throw ActorRequired::of($agent);
        $now = $this->clock->now();

        if (null !== $key) {
            $known = $this->store->runByKey($agent, $key);
            if (null !== $known) {
                return $known;
            }
        }

        if (null !== $definition->dailyCeiling) {
            $spent = $this->store->spending($agent, $now->setTime(0, 0));
            if ($definition->dailyCeiling->isReachedBy($spent['runs'], $spent['costMicros'])) {
                throw DailyCeilingReached::of($agent);
            }
        }

        try {
            return $this->store->transactional(function () use ($agent, $input, $actor, $threadId, $subject, $owner, $key, $now): Run {
                if (null === $threadId) {
                    $thread = new Thread(self::newId(), $agent, $subject, $owner, $now);
                    $this->store->openThread($thread);
                } else {
                    $thread = $this->store->thread($threadId) ?? throw UnknownThread::of($threadId);
                    $this->refuseBusy($thread);
                }

                $run = Run::pending(self::newId(), $thread->id, $agent, $actor, $now, $key);
                $this->store->createRun($run);
                $this->store->append($thread->id, $run->id, EntryKind::UserMessage, [
                    'message' => $this->transcript->record(Message::ofUser($input)),
                ]);

                return $run;
            });
        } catch (RunAlreadyStarted $duplicate) {
            // Le même événement est arrivé par deux programmes à la fois : l'autre a gagné.
            return $this->store->runByKey($agent, $key ?? '') ?? throw $duplicate;
        }
    }

    /**
     * Crée le travail qui poursuit un fil arrêté par un plafond ou par une panne.
     *
     * Rien n'est ajouté au fil : le modèle y retrouve ce qui a été fait, et continue.
     *
     * @param ?Actor $actor au nom de qui poursuivre ; le même acteur que le travail arrêté, à défaut
     *
     * @throws UnknownThread   quand le fil n'existe pas
     * @throws ThreadIsBusy    quand le dernier travail du fil n'est pas fini
     * @throws NothingToResume quand le fil s'est terminé sur une réponse
     */
    public function resume(string $threadId, ?Actor $actor = null): Run
    {
        $thread = $this->store->thread($threadId) ?? throw UnknownThread::of($threadId);
        $last = $this->refuseBusy($thread);

        if (null === $last || !$last->status->canBeResumed() || $this->transcript->endsWithAnswer($this->store->entries($thread->id))) {
            throw NothingToResume::of($threadId);
        }

        $run = Run::pending(self::newId(), $thread->id, $last->agent, $actor ?? $last->actor, $this->clock->now());
        $this->store->createRun($run);

        return $run;
    }

    /**
     * Confie un travail à la file : un autre programme le mènera, sans personne devant l'écran.
     *
     * @throws \LogicException quand l'application n'a pas de file
     */
    public function defer(string $runId): void
    {
        if (null === $this->queue) {
            throw new \LogicException(\sprintf('Aucune file n\'est branchée : aucun service ne tient le contrat « %s ». Activer Symfony Messenger, ou mener le travail sur place.', RunQueue::class));
        }

        $this->queue->push($runId);
    }

    /**
     * Remet en route les travaux dont le programme a disparu, et rend leur nombre.
     *
     * À appeler à intervalle régulier. Les travaux retrouvés repartent par la file s'il y en a
     * une, sur place sinon.
     */
    public function recover(int $limit = 50): int
    {
        $abandoned = $this->store->abandoned($this->clock->now(), $limit);

        foreach ($abandoned as $runId) {
            if (null !== $this->queue) {
                $this->queue->push($runId);
            } else {
                $this->drive($runId);
            }
        }

        return \count($abandoned);
    }

    /**
     * Fait avancer un travail jusqu'à un état de fin, et rend cet état.
     *
     * Le programme prend d'abord le travail en charge : un seul le mène à la fois. Mener un
     * travail déjà fini, ou qu'un autre programme mène, ne fait rien et rend son état du moment.
     * Mener un travail dont le programme a disparu le reprend là où le fil s'arrête.
     *
     * Une erreur levée par qui écoute traverse cet appel : le travail reste pris en charge jusqu'à
     * l'échéance de son bail, puis se reprend comme après une coupure.
     *
     * @param (\Closure(Progress): void)|null $listener appelé à chaque signe de vie du travail
     *
     * @param-immediately-invoked-callable $listener
     *
     * @throws UnknownRun quand le travail n'existe pas
     */
    public function drive(string $runId, ?\Closure $listener = null): Run
    {
        $token = self::newId();
        $run = $this->store->claim($runId, $token, $this->clock->now(), $this->leaseEnd());

        if (null === $run) {
            return $this->store->run($runId) ?? throw UnknownRun::of($runId);
        }

        try {
            $run = $this->finish($run, $token, $listener);
        } catch (LeaseLost) {
            // Un autre programme a repris le travail : celui-ci s'efface, sans rien écrire de plus.
            return $this->store->run($runId) ?? throw UnknownRun::of($runId);
        }

        $this->events?->dispatch(new RunFinished($run));

        return $run;
    }

    /**
     * @param (\Closure(Progress): void)|null $listener
     */
    private function finish(Run $run, string $token, ?\Closure $listener = null): Run
    {
        if ($run->claims > self::MAX_CLAIMS) {
            return $this->fail($run, $token, \sprintf('Le travail a été repris %d fois sans aboutir : il est abandonné.', self::MAX_CLAIMS));
        }

        $agent = $this->agents->get($run->agent);

        try {
            // Tout le travail tourne sous l'identité de son acteur : les outils, et les droits qu'on y juge.
            return $this->gate->during($run->actor, fn (): Run => $this->advance($run, $agent, $token, $listener));
        } catch (UnknownActor $unknown) {
            return $this->fail($run, $token, $unknown->getMessage());
        }
    }

    /**
     * @param (\Closure(Progress): void)|null $listener
     */
    private function advance(Run $run, AgentDefinition $agent, string $token, ?\Closure $listener): Run
    {
        // Le modèle ne reçoit que les outils que son acteur a le droit d'appeler. Les autres lui sont
        // nommés avec la raison du refus : il peut ainsi dire ce qui manque, au lieu de l'ignorer.
        $tools = [];
        $withheld = [];
        foreach ($agent->toolbox->getTools() as $tool) {
            $refusal = $this->gate->refusalOf($tool->getName());

            if (null === $refusal) {
                $tools[] = $tool;
            } else {
                $withheld[$tool->getName()] = $refusal;
            }
        }

        while (true) {
            // Le bail est prolongé à chaque tour : tant que le programme vit, le travail reste le sien.
            $this->store->keep($run, $token, $this->leaseEnd());
            $entries = $this->store->entries($run->threadId);

            // Un outil demandé reçoit toujours une réponse, plafond atteint ou non.
            $next = $this->transcript->nextToolCall($entries);
            if (null !== $next) {
                $this->settle($run, $agent, $token, $next['call'], $next['started'], $listener);

                continue;
            }

            if ($this->transcript->endsWithAnswerOf($entries, $run->id)) {
                return $this->end($run->completed($this->clock->now()), $token);
            }

            $limit = $agent->ceiling->reachedBy($run, $this->clock->now());
            if (null !== $limit) {
                $this->store->append($run->threadId, $run->id, EntryKind::Note, ['code' => 'limit_reached', 'limit' => $limit->value], $token);

                return $this->end($run->stoppedBy($limit, $this->clock->now()), $token);
            }

            try {
                [$message, $usage, $milliseconds] = $this->ask($agent, $tools, $withheld, $entries, $listener);
            } catch (PlatformException|TransportException $failure) {
                return $this->fail($run, $token, \sprintf('%s : %s', $failure::class, $failure->getMessage()));
            }

            $cost = $agent->price->costMicros($usage);
            $this->store->append($run->threadId, $run->id, EntryKind::AssistantMessage, [
                'message' => $this->transcript->record($message),
                'model' => $agent->model,
                'usage' => self::tokens($usage),
                'cost_micros' => $cost,
                'duration_ms' => $milliseconds,
            ], $token);
            $run = $run->afterModelCall($cost);
        }
    }

    /**
     * Demande au modèle la suite du fil.
     *
     * Une panne passagère du fournisseur ou du réseau fait redemander, après une attente : un
     * appel au modèle n'agit sur rien, le refaire est sans risque. Le texte arrivé avant la panne
     * a déjà été transmis à qui écoute.
     *
     * @param list<Tool>                            $tools    les outils offerts au modèle
     * @param array<string, string>                 $withheld la raison du refus de chaque outil retenu
     * @param list<\ArnaudMoncondhuy\Synapse\Entry> $entries
     * @param (\Closure(Progress): void)|null       $listener
     *
     * @return array{AssistantMessage, ?TokenUsageInterface, int}
     */
    private function ask(AgentDefinition $agent, array $tools, array $withheld, array $entries, ?\Closure $listener): array
    {
        $messages = $this->transcript->messages($entries, $agent->instructions().self::withheldNote($withheld));
        $options = ['stream' => true] + $agent->options;

        if ([] !== $tools) {
            $options['tools'] = $tools;
        }

        $attempt = 0;
        while (true) {
            $startedAt = hrtime(true);

            try {
                $result = $agent->platform->invoke($agent->model, $messages, $options)->getResult();

                if ($result instanceof StreamResult) {
                    foreach ($result->getContent() as $delta) {
                        if ($delta instanceof TextDelta && null !== $listener) {
                            $listener(new Progress(ProgressKind::Text, $delta->getText()));
                        }
                    }

                    $message = $result->getAssistantMessage();
                } else {
                    $message = Message::ofAssistant($result);
                    $text = $message->asText();

                    if (null !== $listener && null !== $text && '' !== $text) {
                        $listener(new Progress(ProgressKind::Text, $text));
                    }
                }

                $usage = $result->getMetadata()->get('token_usage');

                return [$message, $usage instanceof TokenUsageInterface ? $usage : null, (int) ((hrtime(true) - $startedAt) / 1_000_000)];
            } catch (PlatformException|TransportExceptionInterface $failure) {
                // Passager : ce que la plateforme dit pouvoir redemander, et toute coupure du réseau,
                // dont un appel resté muet jusqu'au délai du client HTTP.
                $transient = $failure instanceof RetryableExceptionInterface || $failure instanceof TransportExceptionInterface;

                if (!$transient || !isset(self::RETRY_DELAYS[$attempt])) {
                    throw $failure;
                }

                $this->clock->sleep(self::RETRY_DELAYS[$attempt++]);
            }
        }
    }

    /**
     * Donne sa réponse à un appel d'outil : l'exécute, ou dit pourquoi il ne l'a pas été.
     *
     * Un outil parti sans avoir rendu de résultat a été coupé en route. S'il ne fait que lire,
     * ou s'il se déclare sans risque à rejouer, il repart. Sinon rien n'est rejoué : le modèle
     * apprend que l'état est inconnu, et vérifie avant de recommencer.
     *
     * @param (\Closure(Progress): void)|null $listener
     */
    private function settle(Run $run, AgentDefinition $agent, string $token, ToolCall $call, bool $started, ?\Closure $listener): void
    {
        if ($started && !self::canBeReplayed($agent, $call)) {
            $this->answer($run, $token, $call, \sprintf(
                'L\'outil « %s » a été interrompu avant de rendre son résultat : on ne sait pas s\'il a agi. Vérifie l\'état avant de le rappeler.',
                $call->getName(),
            ), ['failed' => true, 'interrupted' => true]);
            $listener?->__invoke(new Progress(ProgressKind::ToolFailed, $call->getName()));

            return;
        }

        // Le droit est jugé de nouveau au moment d'agir : la liste montrée au modèle ne suffit pas.
        $refusal = $this->gate->refusalOf($call->getName());
        if (null !== $refusal) {
            $this->answer($run, $token, $call, \sprintf('L\'outil « %s » t\'est refusé : %s. Rien n\'a été fait.', $call->getName(), $refusal), ['failed' => true, 'refused' => true]);
            $listener?->__invoke(new Progress(ProgressKind::ToolFailed, $call->getName()));

            return;
        }

        if (!$started) {
            $this->store->append($run->threadId, $run->id, EntryKind::ToolStarted, ['tool' => $call->getName(), 'call' => $call->getId()], $token);
        }

        $listener?->__invoke(new Progress(ProgressKind::ToolStarted, $call->getName()));

        try {
            $content = $this->toolResults->convert($agent->toolbox->execute($call)) ?? '';
        } catch (ToolboxException|AgentException $failure) {
            $this->answer($run, $token, $call, $this->explain($agent, $call, $failure), [
                'failed' => true,
                'error' => \sprintf('%s : %s', ($failure->getPrevious() ?? $failure)::class, ($failure->getPrevious() ?? $failure)->getMessage()),
            ]);
            $listener?->__invoke(new Progress(ProgressKind::ToolFailed, $call->getName()));

            return;
        }

        $this->answer($run, $token, $call, $this->bounded($content), ['failed' => false]);
        $listener?->__invoke(new Progress(ProgressKind::ToolFinished, $call->getName()));
    }

    /**
     * @param array<string, mixed> $facts
     */
    private function answer(Run $run, string $token, ToolCall $call, string $content, array $facts): void
    {
        $this->store->append($run->threadId, $run->id, EntryKind::ToolResult, [
            'message' => $this->transcript->record(Message::ofToolCall($call, new Text($content))),
        ] + $facts, $token);
    }

    /**
     * Ce que le modèle lit quand un outil n'a pas rendu de résultat.
     *
     * Quatre cas, et le modèle doit pouvoir les distinguer : des arguments à corriger, un droit
     * qui manque, une règle du métier qui dit non — rien n'a été fait dans ces trois cas —, et une
     * panne, après laquelle on ne sait pas ce qui a été fait.
     */
    private function explain(AgentDefinition $agent, ToolCall $call, \Throwable $failure): string
    {
        $name = $call->getName();

        if ($failure instanceof ToolNotFoundException) {
            $names = array_map(static fn (Tool $tool): string => $tool->getName(), $agent->toolbox->getTools());

            return \sprintf('L\'outil « %s » n\'existe pas. Outils disponibles : %s.', $name, [] === $names ? 'aucun' : implode(', ', $names));
        }

        $cause = $failure->getPrevious() ?? $failure;

        if ($failure instanceof InvalidToolCallArgumentsException || $cause instanceof \TypeError) {
            return \sprintf(
                'L\'outil « %s » n\'a pas pu lire ces arguments : %s Rien n\'a été fait. Paramètres attendus : %s. Corrige-les et rappelle-le.',
                $name,
                self::sentence($cause instanceof \TypeError ? 'une valeur manque ou n\'a pas le bon type' : $failure->getMessage()),
                self::parametersOf($agent, $name),
            );
        }

        $refusal = $this->gate->refusalIn($cause);
        if (null !== $refusal) {
            return \sprintf('L\'outil « %s » t\'est refusé : %s. Rien n\'a été fait.', $name, $refusal);
        }

        if ($cause instanceof \DomainException) {
            return \sprintf('L\'outil « %s » a refusé : %s Rien n\'a été fait.', $name, self::sentence($cause->getMessage()));
        }

        if ($failure instanceof ToolExecutionExceptionInterface) {
            return \sprintf('L\'outil « %s » est tombé en panne. Rien ne garantit que l\'action a eu lieu : vérifie l\'état avant de recommencer.', $name);
        }

        return \sprintf('L\'outil « %s » n\'a pas pu rendre de résultat : %s', $name, self::sentence($failure->getMessage()));
    }

    /**
     * Coupe un résultat trop long, et le dit : un résultat qui déborde chasse le reste du fil.
     */
    private function bounded(string $content): string
    {
        $length = mb_strlen($content);

        if ($length <= $this->toolResultLimit) {
            return $content;
        }

        return mb_substr($content, 0, $this->toolResultLimit).\sprintf(
            "\n[Résultat coupé : %d caractères rendus sur %d. Précise ta demande pour en recevoir moins.]",
            $this->toolResultLimit,
            $length,
        );
    }

    /**
     * Ce que la consigne dit des outils retenus. Rien, quand l'acteur a droit à tous.
     *
     * @param array<string, string> $withheld
     */
    private static function withheldNote(array $withheld): string
    {
        if ([] === $withheld) {
            return '';
        }

        $lines = [];
        foreach ($withheld as $tool => $refusal) {
            $lines[] = \sprintf('- %s : %s', $tool, $refusal);
        }

        return "\n\nCes outils existent, mais ils te sont refusés pour ce travail :\n".implode("\n", $lines)
            ."\nSi la demande en dépend, dis ce qui est refusé et pourquoi, sans chercher à le contourner.";
    }

    private static function sentence(string $message): string
    {
        return rtrim(trim($message), '.').'.';
    }

    private static function parametersOf(AgentDefinition $agent, string $name): string
    {
        foreach ($agent->toolbox->getTools() as $tool) {
            if ($tool->getName() === $name) {
                $parameters = json_encode($tool->getParameters()['properties'] ?? new \stdClass(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

                return false === $parameters ? 'inconnus' : $parameters;
            }
        }

        return 'inconnus';
    }

    private static function canBeReplayed(AgentDefinition $agent, ToolCall $call): bool
    {
        foreach ($agent->toolbox->getTools() as $tool) {
            if ($tool->getName() === $call->getName()) {
                return $tool->isReadOnly() || $tool->isIdempotent();
            }
        }

        return false;
    }

    /**
     * Le dernier travail du fil, pourvu qu'il soit fini.
     */
    private function refuseBusy(Thread $thread): ?Run
    {
        $last = $this->store->lastRun($thread->id);

        if (null !== $last && !$last->status->isFinished()) {
            throw ThreadIsBusy::of($thread->id);
        }

        return $last;
    }

    /**
     * Enregistre l'état de fin d'un travail et rend son bail.
     */
    private function end(Run $run, string $token): Run
    {
        $this->store->release($run, $token);

        return $run;
    }

    /**
     * Met un travail en panne, et écrit pourquoi dans son fil.
     */
    private function fail(Run $run, string $token, string $error): Run
    {
        $this->store->append($run->threadId, $run->id, EntryKind::Note, ['code' => 'failed', 'error' => $error], $token);

        return $this->end($run->failed($error, $this->clock->now()), $token);
    }

    private function leaseEnd(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('+%d seconds', $this->leaseSeconds));
    }

    /**
     * @return array{input: ?int, cached: ?int, output: ?int, thinking: ?int}|null
     */
    private static function tokens(?TokenUsageInterface $usage): ?array
    {
        if (null === $usage) {
            return null;
        }

        return [
            'input' => $usage->getPromptTokens(),
            'cached' => $usage->getCachedTokens(),
            'output' => $usage->getCompletionTokens(),
            'thinking' => $usage->getThinkingTokens(),
        ];
    }

    private static function newId(): string
    {
        return Uuid::v7()->toRfc4122();
    }
}
