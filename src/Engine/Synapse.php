<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\NothingToResume;
use ArnaudMoncondhuy\Synapse\Progress;
use ArnaudMoncondhuy\Synapse\ProgressKind;
use ArnaudMoncondhuy\Synapse\Run;
use ArnaudMoncondhuy\Synapse\RunStatus;
use ArnaudMoncondhuy\Synapse\Thread;
use ArnaudMoncondhuy\Synapse\ThreadIsBusy;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use ArnaudMoncondhuy\Synapse\UnknownRun;
use ArnaudMoncondhuy\Synapse\UnknownThread;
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

    public function __construct(
        private ThreadStore $store,
        private Agents $agents,
        private ClockInterface $clock,
        private Transcript $transcript = new Transcript(),
        private ToolResultConverter $toolResults = new ToolResultConverter(),
    ) {
    }

    /**
     * Pose une demande sur un fil et crée le travail qui y répondra, sans le faire avancer.
     *
     * @param ?string $threadId le fil à poursuivre, ou rien pour en ouvrir un
     * @param ?string $subject  ce sur quoi porte un fil qu'on ouvre, au choix de l'application
     * @param ?string $owner    à qui appartient un fil qu'on ouvre, au choix de l'application
     *
     * @throws UnknownThread quand le fil nommé n'existe pas
     * @throws ThreadIsBusy  quand le dernier travail du fil n'est pas fini
     */
    public function start(string $agent, string $input, ?string $threadId = null, ?string $subject = null, ?string $owner = null): Run
    {
        $this->agents->get($agent);
        $now = $this->clock->now();

        if (null === $threadId) {
            $thread = new Thread(self::newId(), $agent, $subject, $owner, $now);
            $this->store->openThread($thread);
        } else {
            $thread = $this->store->thread($threadId) ?? throw UnknownThread::of($threadId);
            $this->refuseBusy($thread);
        }

        $run = Run::pending(self::newId(), $thread->id, $agent, $now);
        $this->store->saveRun($run);
        $this->store->append($thread->id, $run->id, EntryKind::UserMessage, [
            'message' => $this->transcript->record(Message::ofUser($input)),
        ]);

        return $run;
    }

    /**
     * Crée le travail qui poursuit un fil arrêté par un plafond ou par une panne.
     *
     * Rien n'est ajouté au fil : le modèle y retrouve ce qui a été fait, et continue.
     *
     * @throws UnknownThread   quand le fil n'existe pas
     * @throws ThreadIsBusy    quand le dernier travail du fil n'est pas fini
     * @throws NothingToResume quand le fil s'est terminé sur une réponse
     */
    public function resume(string $threadId): Run
    {
        $thread = $this->store->thread($threadId) ?? throw UnknownThread::of($threadId);
        $last = $this->refuseBusy($thread);

        if (null === $last || !$last->status->canBeResumed() || $this->transcript->endsWithAnswer($this->store->entries($thread->id))) {
            throw NothingToResume::of($threadId);
        }

        $run = Run::pending(self::newId(), $thread->id, $last->agent, $this->clock->now());
        $this->store->saveRun($run);

        return $run;
    }

    /**
     * Fait avancer un travail jusqu'à un état de fin, et rend cet état.
     *
     * Mener un travail déjà fini ne fait rien. Mener un travail resté « en cours » le reprend
     * là où le fil s'arrête.
     *
     * @param (\Closure(Progress): void)|null $listener appelé à chaque signe de vie du travail
     *
     * @throws UnknownRun quand le travail n'existe pas
     */
    public function drive(string $runId, ?\Closure $listener = null): Run
    {
        $run = $this->store->run($runId) ?? throw UnknownRun::of($runId);

        if ($run->status->isFinished()) {
            return $run;
        }

        $agent = $this->agents->get($run->agent);

        if (RunStatus::Pending === $run->status) {
            $run = $this->save($run->started($this->clock->now()));
        }

        while (true) {
            $entries = $this->store->entries($run->threadId);

            // Un outil demandé reçoit toujours une réponse, plafond atteint ou non.
            $next = $this->transcript->nextToolCall($entries);
            if (null !== $next) {
                $this->settle($run, $agent, $next['call'], $next['started'], $listener);

                continue;
            }

            if ($this->transcript->endsWithAnswerOf($entries, $run->id)) {
                return $this->save($run->completed($this->clock->now()));
            }

            $limit = $agent->ceiling->reachedBy($run, $this->clock->now());
            if (null !== $limit) {
                $this->store->append($run->threadId, $run->id, EntryKind::Note, ['code' => 'limit_reached', 'limit' => $limit->value]);

                return $this->save($run->stoppedBy($limit, $this->clock->now()));
            }

            try {
                [$message, $usage, $milliseconds] = $this->ask($agent, $entries, $listener);
            } catch (PlatformException|TransportException $failure) {
                $error = \sprintf('%s : %s', $failure::class, $failure->getMessage());
                $this->store->append($run->threadId, $run->id, EntryKind::Note, ['code' => 'failed', 'error' => $error]);

                return $this->save($run->failed($error, $this->clock->now()));
            }

            $cost = $agent->price->costMicros($usage);
            $this->store->append($run->threadId, $run->id, EntryKind::AssistantMessage, [
                'message' => $this->transcript->record($message),
                'model' => $agent->model,
                'usage' => self::tokens($usage),
                'cost_micros' => $cost,
                'duration_ms' => $milliseconds,
            ]);
            $run = $this->save($run->afterModelCall($cost));
        }
    }

    /**
     * Demande au modèle la suite du fil.
     *
     * Une panne passagère du fournisseur fait redemander, après une attente. Le texte arrivé
     * avant la panne a déjà été transmis à qui écoute.
     *
     * @param list<\ArnaudMoncondhuy\Synapse\Entry> $entries
     * @param (\Closure(Progress): void)|null       $listener
     *
     * @return array{AssistantMessage, ?TokenUsageInterface, int}
     */
    private function ask(AgentDefinition $agent, array $entries, ?\Closure $listener): array
    {
        $messages = $this->transcript->messages($entries, $agent->instructions());
        $options = ['stream' => true] + $agent->options;

        $tools = $agent->toolbox->getTools();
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
            } catch (PlatformException $failure) {
                if (!$failure instanceof RetryableExceptionInterface || !isset(self::RETRY_DELAYS[$attempt])) {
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
    private function settle(Run $run, AgentDefinition $agent, ToolCall $call, bool $started, ?\Closure $listener): void
    {
        if ($started && !self::canBeReplayed($agent, $call)) {
            $this->answer($run, $call, \sprintf(
                'L\'outil « %s » a été interrompu avant de rendre son résultat : on ne sait pas s\'il a agi. Vérifie l\'état avant de le rappeler.',
                $call->getName(),
            ), ['failed' => true, 'interrupted' => true]);
            $listener?->__invoke(new Progress(ProgressKind::ToolFailed, $call->getName()));

            return;
        }

        if (!$started) {
            $this->store->append($run->threadId, $run->id, EntryKind::ToolStarted, ['tool' => $call->getName(), 'call' => $call->getId()]);
        }

        $listener?->__invoke(new Progress(ProgressKind::ToolStarted, $call->getName()));

        try {
            $content = $this->toolResults->convert($agent->toolbox->execute($call)) ?? '';
        } catch (ToolboxException|AgentException $failure) {
            $this->answer($run, $call, self::explain($agent, $call, $failure), [
                'failed' => true,
                'error' => \sprintf('%s : %s', ($failure->getPrevious() ?? $failure)::class, ($failure->getPrevious() ?? $failure)->getMessage()),
            ]);
            $listener?->__invoke(new Progress(ProgressKind::ToolFailed, $call->getName()));

            return;
        }

        $this->answer($run, $call, $content, ['failed' => false]);
        $listener?->__invoke(new Progress(ProgressKind::ToolFinished, $call->getName()));
    }

    /**
     * @param array<string, mixed> $facts
     */
    private function answer(Run $run, ToolCall $call, string $content, array $facts): void
    {
        $this->store->append($run->threadId, $run->id, EntryKind::ToolResult, [
            'message' => $this->transcript->record(Message::ofToolCall($call, new Text($content))),
        ] + $facts);
    }

    /**
     * Ce que le modèle lit quand un outil n'a pas pu rendre de résultat.
     */
    private static function explain(AgentDefinition $agent, ToolCall $call, \Throwable $failure): string
    {
        if ($failure instanceof ToolNotFoundException) {
            $names = array_map(static fn (Tool $tool): string => $tool->getName(), $agent->toolbox->getTools());

            return \sprintf('L\'outil « %s » n\'existe pas. Outils disponibles : %s.', $call->getName(), [] === $names ? 'aucun' : implode(', ', $names));
        }

        if ($failure instanceof InvalidToolCallArgumentsException) {
            return \sprintf('L\'outil « %s » a refusé ces arguments : %s Corrige-les et rappelle-le.', $call->getName(), rtrim($failure->getMessage(), '.').'.');
        }

        if ($failure instanceof ToolExecutionExceptionInterface && null !== $failure->getPrevious()) {
            return \sprintf(
                'L\'outil « %s » a échoué : %s Rien ne garantit que l\'action a eu lieu : vérifie avant de recommencer.',
                $call->getName(),
                rtrim($failure->getPrevious()->getMessage(), '.').'.',
            );
        }

        return \sprintf('L\'outil « %s » n\'a pas pu rendre de résultat : %s', $call->getName(), rtrim($failure->getMessage(), '.').'.');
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

    private function save(Run $run): Run
    {
        $this->store->saveRun($run);

        return $run;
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
