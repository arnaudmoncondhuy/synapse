<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\ActorRequired;
use ArnaudMoncondhuy\Synapse\Approval;
use ArnaudMoncondhuy\Synapse\ApprovalNotAllowed;
use ArnaudMoncondhuy\Synapse\ApprovalRequested;
use ArnaudMoncondhuy\Synapse\DailyCeilingReached;
use ArnaudMoncondhuy\Synapse\Entry;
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
use ArnaudMoncondhuy\Synapse\RunStatus;
use ArnaudMoncondhuy\Synapse\Thread;
use ArnaudMoncondhuy\Synapse\ThreadIsBusy;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use ArnaudMoncondhuy\Synapse\UnknownActor;
use ArnaudMoncondhuy\Synapse\UnknownApproval;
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
use Symfony\AI\Platform\Message\MessageBag;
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
 *
 * Un geste que la règle d'accord de l'agent réserve à une personne ne part pas : le travail
 * s'arrête et attend. La personne qui l'accorde l'exécute elle-même, sous son identité et avec
 * ses droits ; celle qui le refuse le dit au modèle, qui s'adapte.
 */
final readonly class Synapse
{
    /**
     * Les attentes, en secondes, avant de redemander au fournisseur après une panne passagère.
     */
    private const array RETRY_DELAYS = [2, 6];

    /**
     * Combien de fois un travail peut être repris avant d'être déclaré en panne : un travail
     * qui fait tomber son programme à chaque reprise ne doit pas tourner sans fin.
     */
    private const int MAX_RECOVERIES = 5;

    /**
     * Ce que lit le modèle chargé de résumer le début d'un fil.
     */
    private const string SUMMARY_INSTRUCTIONS = <<<'TEXTE'
        Tu résumes le début d'un échange entre une personne, ou un événement, et un agent qui dispose d'outils. L'agent lira ton résumé à la place de ce début pour poursuivre son travail : ce que tu oublies est perdu pour lui.

        Garde, dans cet ordre :
        1. ce qui a été demandé, et ce qui reste à faire ;
        2. ce que la personne a dit d'elle, de ses préférences et de ses consignes ;
        3. les faits appris, avec leurs noms, identifiants, dates et nombres recopiés à l'identique ;
        4. ce que les outils ont fait ou changé, et ce qui a été refusé ou a échoué, avec la raison.

        Laisse de côté les formules de politesse et le détail des résultats d'outils dont l'agent a déjà tiré sa réponse. N'invente rien, ne commente pas, ne t'adresse à personne. Écris en français, en phrases courtes, sans dépasser 400 mots.
        TEXTE;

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
            return $this->store->transactional(function () use ($agent, $definition, $input, $actor, $threadId, $subject, $owner, $key, $now): Run {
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
                ] + $this->contextOf($definition, $thread, $actor));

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
     * Remet en route les travaux dont le programme a disparu, annule ceux dont la décision
     * attendue n'est jamais venue, et rend leur nombre.
     *
     * À appeler à intervalle régulier. Les travaux retrouvés repartent par la file s'il y en a
     * une, sur place sinon.
     */
    public function recover(int $limit = 50): int
    {
        $now = $this->clock->now();
        $abandoned = $this->store->abandoned($now, $limit);

        foreach ($abandoned as $runId) {
            if (null !== $this->queue) {
                $this->queue->push($runId);
            } else {
                $this->drive($runId);
            }
        }

        $cancelled = 0;
        foreach ($this->store->overdue($now, $limit) as $runId) {
            $cancelled += $this->expire($runId) ? 1 : 0;
        }

        return \count($abandoned) + $cancelled;
    }

    /**
     * Le geste sur lequel un travail attend la décision d'une personne. Rien, s'il n'attend pas.
     */
    public function approvalOf(string $runId): ?Approval
    {
        $run = $this->store->run($runId);

        if (null === $run || RunStatus::AwaitingApproval !== $run->status) {
            return null;
        }

        $next = $this->transcript->nextToolCall($this->store->entries($run->threadId));

        return null === $next || null === $next['request'] ? null : self::approval($run, $next['request'], $next['call']);
    }

    /**
     * Accorde le geste qu'un travail propose, et l'exécute aussitôt.
     *
     * Le geste part sous l'identité en place, celle de la personne qui accorde, et avec ses
     * droits : l'agent a proposé, c'est elle qui agit. Le travail attend ensuite d'être mené, sur
     * place ou par la file, pour que le modèle lise le résultat et poursuive.
     *
     * @param int                             $request  la demande accordée, telle que {@see Approval} la nomme
     * @param (\Closure(Progress): void)|null $listener appelé quand l'outil part, puis quand il a rendu
     *
     * @param-immediately-invoked-callable $listener
     *
     * @throws UnknownRun         quand le travail n'existe pas
     * @throws UnknownApproval    quand cette demande n'attend pas, ou plus, de décision
     * @throws ApprovalNotAllowed quand l'identité en place n'a pas le droit de faire ce geste
     */
    public function approve(string $runId, int $request, ?\Closure $listener = null): Run
    {
        $by = $this->gate->actor() ?? throw ApprovalNotAllowed::nobody();
        $waiting = $this->approvalOf($runId) ?? throw $this->noApproval($runId, $request);

        if ($waiting->request !== $request) {
            throw UnknownApproval::of($runId, $request);
        }

        // Jugé avant de rien prendre : sans le droit, la demande reste en attente d'une autre personne.
        $refusal = $this->gate->refusalOf($waiting->tool);
        if (null !== $refusal) {
            throw ApprovalNotAllowed::because($waiting->tool, $refusal);
        }

        [$run, $token, $call] = $this->takeDecision($runId, $request);
        $agent = $this->agents->get($run->agent);

        try {
            $this->store->append($run->threadId, $run->id, EntryKind::ApprovalDecided, ['request' => $request, 'decision' => 'granted', 'by' => $by->identifier], $token);
            $run = $this->perform($run, $agent, $token, $call, false, $listener);

            return $this->end($run->readyAgain(), $token);
        } catch (LeaseLost) {
            return $this->store->run($runId) ?? throw UnknownRun::of($runId);
        }
    }

    /**
     * Refuse le geste qu'un travail propose : rien n'est fait, et le modèle l'apprend.
     *
     * Le travail attend ensuite d'être mené, sur place ou par la file, pour que le modèle s'adapte.
     *
     * @param int     $request la demande refusée, telle que {@see Approval} la nomme
     * @param ?string $reason  ce que la personne en dit, rapporté tel quel au modèle
     *
     * @throws UnknownRun         quand le travail n'existe pas
     * @throws UnknownApproval    quand cette demande n'attend pas, ou plus, de décision
     * @throws ApprovalNotAllowed quand aucune identité n'est en place
     */
    public function refuse(string $runId, int $request, ?string $reason = null): Run
    {
        $by = $this->gate->actor() ?? throw ApprovalNotAllowed::nobody();
        [$run, $token, $call] = $this->takeDecision($runId, $request);
        $reason = null === $reason || '' === trim($reason) ? null : trim($reason);

        try {
            $this->store->append($run->threadId, $run->id, EntryKind::ApprovalDecided, ['request' => $request, 'decision' => 'refused', 'by' => $by->identifier, 'reason' => $reason], $token);
            $this->answer($run, $token, $call, \sprintf(
                'Une personne a refusé que l\'outil « %s » soit appelé%s Rien n\'a été fait. Ne le rappelle pas pour ce geste : adapte-toi, ou dis ce qui a été refusé.',
                $call->getName(),
                null === $reason ? '.' : ' : '.self::sentence($reason),
            ), ['failed' => true, 'refused' => true]);

            return $this->end($run->readyAgain(), $token);
        } catch (LeaseLost) {
            return $this->store->run($runId) ?? throw UnknownRun::of($runId);
        }
    }

    /**
     * Fait avancer un travail jusqu'à un état de fin, et rend cet état.
     *
     * Le programme prend d'abord le travail en charge : un seul le mène à la fois. Mener un
     * travail déjà fini, qui attend une décision ou qu'un autre programme mène ne fait rien, et
     * rend son état du moment. Mener un travail dont le programme a disparu le reprend là où le
     * fil s'arrête.
     *
     * Le travail est rendu fini, ou arrêté sur un geste qui attend la décision d'une personne.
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

        if ($run->status->isFinished()) {
            $this->events?->dispatch(new RunFinished($run));
        } elseif (null !== $approval = $this->approvalOf($run->id)) {
            $this->events?->dispatch(new ApprovalRequested($run, $approval));
        }

        return $run;
    }

    /**
     * @param (\Closure(Progress): void)|null $listener
     */
    private function finish(Run $run, string $token, ?\Closure $listener = null): Run
    {
        if ($run->recoveries >= self::MAX_RECOVERIES) {
            return $this->fail($run, $token, \sprintf('Le travail a été repris %d fois sans aboutir : il est abandonné.', self::MAX_RECOVERIES));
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

        // Les outils du moteur lui-même : ils ne touchent pas aux données de l'application.
        array_push($tools, ...$agent->ownTools(null !== $this->notebookOf($agent, $run), null === $run->parentId));

        $entries = [];

        while (true) {
            // Le bail est prolongé à chaque tour : tant que le programme vit, le travail reste le sien.
            $this->store->keep($run, $token, $this->leaseEnd());

            // Le fil n'est lu en entier qu'une fois : ensuite, seules ses nouvelles lignes le sont.
            array_push($entries, ...$this->store->entries($run->threadId, [] === $entries ? 0 : $entries[\count($entries) - 1]->sequence));

            // Un outil demandé reçoit toujours une réponse, plafond atteint ou non.
            $next = $this->transcript->nextToolCall($entries);
            if (null !== $next) {
                $settled = null === $next['request'] ? $this->settle($run, $agent, $token, $next['call'], $next['started'], $listener) : null;
                if (null !== $settled) {
                    $run = $settled;

                    continue;
                }

                // Le geste attend une personne : le travail s'arrête là, et rend son bail.
                $now = $this->clock->now();

                return $this->end($run->awaitingApproval($now, $now->modify(\sprintf('+%d seconds', $agent->approval->seconds))), $token);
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
                $summarized = $this->summarize($run, $agent, $token, $entries);

                if (null !== $summarized) {
                    $run = $summarized;
                    $listener?->__invoke(new Progress(ProgressKind::Summarized, ''));

                    continue;
                }

                [$message, $usage, $milliseconds] = $this->ask($agent, $tools, $withheld, $entries, $listener);
            } catch (PlatformException|TransportException $failure) {
                return $this->fail($run, $token, \sprintf('%s : %s', $failure::class, $failure->getMessage()));
            }

            $cost = $agent->price->costMicros($usage);
            $this->store->append($run->threadId, $run->id, EntryKind::AssistantMessage, [
                'message' => $this->transcript->record($message),
                'model' => $agent->model,
                'thinking' => $agent->thinking?->value,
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
     * @param list<Tool>                      $tools    les outils offerts au modèle
     * @param array<string, string>           $withheld la raison du refus de chaque outil retenu
     * @param list<Entry>                     $entries
     * @param (\Closure(Progress): void)|null $listener
     *
     * @return array{AssistantMessage, ?TokenUsageInterface, int}
     */
    private function ask(AgentDefinition $agent, array $tools, array $withheld, array $entries, ?\Closure $listener): array
    {
        // Un travail lui-même confié ne délègue pas : l'outil ne lui est pas offert, et la consigne n'en dit rien.
        $delegates = [] !== array_filter($tools, static fn (Tool $tool): bool => Delegation::TOOL === $tool->getName());

        $messages = $this->transcript->messages(
            $entries,
            $agent->instructions().$agent->skills->note().($agent->memory?->note() ?? '').($delegates ? $agent->delegation->note() : '').self::withheldNote($withheld).self::approvalNote($agent, $tools),
        );
        $options = ['stream' => true] + $agent->options;

        if ([] !== $tools) {
            $options['tools'] = $tools;
        }

        return $this->invoke($agent, $messages, $options, $listener);
    }

    /**
     * Résume le début d'un fil devenu trop long, et rend le travail avec ce que le résumé a coûté.
     *
     * Le résumé est une ligne de plus : les lignes qu'il couvre restent dans le fil, le modèle
     * ne les relit plus. La fin du fil est gardée mot pour mot, et la demande en cours aussi.
     *
     * @param list<Entry> $entries
     *
     * @return ?Run rien, quand le fil tient encore ou qu'il n'y a rien à résumer
     */
    private function summarize(Run $run, AgentDefinition $agent, string $token, array $entries): ?Run
    {
        if ($this->transcript->lastPromptSize($entries) <= $agent->summarizeAbove) {
            return null;
        }

        // Un quart de la taille permise reste mot pour mot, à trois caractères environ par token.
        $until = $this->transcript->cut($entries, (int) ($agent->summarizeAbove * 3 / 4));
        if (null === $until) {
            return null;
        }

        $messages = new MessageBag(Message::forSystem(self::SUMMARY_INSTRUCTIONS), Message::ofUser($this->transcript->narrate($entries, $until)));
        [$message, $usage, $milliseconds] = $this->invoke($agent, $messages, $agent->options, null);

        $text = trim($message->asText() ?? '');
        if ('' === $text) {
            // Un résumé vide ferait oublier tout le début : le début du récit le remplace, coupé.
            $text = mb_substr($this->transcript->narrate($entries, $until), 0, 4000);
        }

        $request = $this->transcript->requestWithin($entries, $until);
        if (null !== $request) {
            $text .= "\n\nLa demande en cours, mot pour mot : « ".$request.' »';
        }

        $cost = $agent->price->costMicros($usage);
        $this->store->append($run->threadId, $run->id, EntryKind::Summary, [
            'text' => $text,
            'covers' => $until,
            'model' => $agent->model,
            'usage' => self::tokens($usage),
            'cost_micros' => $cost,
            'duration_ms' => $milliseconds,
        ], $token);

        return $run->afterSpending($cost);
    }

    /**
     * Appelle le modèle, et redemande après une panne passagère.
     *
     * @param array<string, mixed>            $options
     * @param (\Closure(Progress): void)|null $listener
     *
     * @return array{AssistantMessage, ?TokenUsageInterface, int}
     */
    private function invoke(AgentDefinition $agent, MessageBag $messages, array $options, ?\Closure $listener): array
    {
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
     * Un geste que la règle d'accord de l'agent réserve à une personne ne reçoit pas de réponse :
     * la demande d'accord est écrite, et c'est la décision qui répondra.
     *
     * @param (\Closure(Progress): void)|null $listener
     *
     * @return ?Run le travail, avec ce que l'outil a dépensé, quand l'appel a reçu sa réponse ; rien
     *              quand il attend une décision
     */
    private function settle(Run $run, AgentDefinition $agent, string $token, ToolCall $call, bool $started, ?\Closure $listener): ?Run
    {
        if ($started && !self::canBeReplayed($agent, $call)) {
            $this->answer($run, $token, $call, \sprintf(
                'L\'outil « %s » a été interrompu avant de rendre son résultat : on ne sait pas s\'il a agi. Vérifie l\'état avant de le rappeler.',
                $call->getName(),
            ), ['failed' => true, 'interrupted' => true]);
            $listener?->__invoke(new Progress(ProgressKind::ToolFailed, $call->getName()));

            return $run;
        }

        // Le droit est jugé de nouveau au moment d'agir : la liste montrée au modèle ne suffit pas.
        $refusal = $this->gate->refusalOf($call->getName());
        if (null !== $refusal) {
            $this->answer($run, $token, $call, \sprintf('L\'outil « %s » t\'est refusé : %s. Rien n\'a été fait.', $call->getName(), $refusal), ['failed' => true, 'refused' => true]);
            $listener?->__invoke(new Progress(ProgressKind::ToolFailed, $call->getName()));

            return $run;
        }

        if (!$started && self::needsApproval($agent, $call)) {
            try {
                $gesture = ['gesture' => $agent->describe($call)];
            } catch (\Throwable $unreadable) {
                // Des arguments que l'outil ne sait pas lire : la demande part sans phrase, et le
                // fil garde pourquoi. L'outil le dira lui-même s'il est appelé.
                $gesture = ['gesture' => null, 'gesture_error' => \sprintf('%s : %s', $unreadable::class, $unreadable->getMessage())];
            }

            $this->store->append($run->threadId, $run->id, EntryKind::ApprovalRequested, ['tool' => $call->getName(), 'call' => $call->getId(), 'arguments' => $call->getArguments()] + $gesture, $token);
            $listener?->__invoke(new Progress(ProgressKind::ApprovalRequested, $call->getName()));

            return null;
        }

        return $this->perform($run, $agent, $token, $call, $started, $listener);
    }

    /**
     * Exécute un outil sous l'identité en place, et écrit ce qu'il rend ou pourquoi il n'a rien rendu.
     *
     * @param (\Closure(Progress): void)|null $listener
     *
     * @return Run le travail, avec ce que l'outil a dépensé
     */
    private function perform(Run $run, AgentDefinition $agent, string $token, ToolCall $call, bool $started, ?\Closure $listener): Run
    {
        if (!$started) {
            $this->store->append($run->threadId, $run->id, EntryKind::ToolStarted, ['tool' => $call->getName(), 'call' => $call->getId()], $token);
        }

        $listener?->__invoke(new Progress(ProgressKind::ToolStarted, $call->getName()));

        $facts = [];

        try {
            if ($agent->owns($call->getName())) {
                [$content, $spent, $facts] = $this->own($run, $agent, $token, $call);
                $run = $run->afterSpending($spent);
            } else {
                $content = $this->toolResults->convert($agent->toolbox->execute($call)) ?? '';
            }
        } catch (\DomainException $refused) {
            // Un outil du moteur qui dit non : le modèle lit pourquoi, et rien n'a été fait.
            $this->answer($run, $token, $call, \sprintf('L\'outil « %s » a refusé : %s Rien n\'a été fait.', $call->getName(), self::sentence($refused->getMessage())), ['failed' => true]);
            $listener?->__invoke(new Progress(ProgressKind::ToolFailed, $call->getName()));

            return $run;
        } catch (ToolboxException|AgentException $failure) {
            $this->answer($run, $token, $call, $this->explain($agent, $call, $failure), [
                'failed' => true,
                'error' => \sprintf('%s : %s', ($failure->getPrevious() ?? $failure)::class, ($failure->getPrevious() ?? $failure)->getMessage()),
            ]);
            $listener?->__invoke(new Progress(ProgressKind::ToolFailed, $call->getName()));

            return $run;
        }

        $this->answer($run, $token, $call, $this->bounded($content), ['failed' => false] + $facts);
        $listener?->__invoke(new Progress(ProgressKind::ToolFinished, $call->getName()));

        return $run;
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
     * Exécute un outil que le moteur offre lui-même.
     *
     * @return array{string, int, array<string, mixed>} ce que l'outil rend, ce qu'il a dépensé en
     *                                                  millionièmes de dollar, et ce que le fil en retient
     *
     * @throws \DomainException quand l'outil refuse ce qu'on lui demande
     */
    private function own(Run $run, AgentDefinition $agent, string $token, ToolCall $call): array
    {
        $text = static fn (string $name): string => \is_string($call->getArguments()[$name] ?? null) ? $call->getArguments()[$name] : '';

        if (Skills::TOOL === $call->getName()) {
            return [$agent->skills->open($text('name')), 0, []];
        }

        if (Delegation::TOOL === $call->getName()) {
            return $this->delegate($run, $agent, $token, $text('agent'), $text('task'));
        }

        $notebook = $this->notebookOf($agent, $run);
        if (null === $agent->memory || null === $notebook) {
            throw new \DomainException('Ce fil n\'a pas de carnet de notes');
        }

        return [match ($call->getName()) {
            Memory::WRITE => $agent->memory->write($notebook, $text('name'), $text('summary'), $text('text'), $this->clock->now()),
            Memory::READ => $agent->memory->read($notebook, $text('name')),
            default => throw new \DomainException('Cet outil n\'existe pas'),
        }, 0, []];
    }

    /**
     * Confie une tâche à un autre agent, mène son travail sur place et rend son compte rendu.
     *
     * Le travail confié a son propre fil et agit au nom du même acteur. Il porte une clé tirée
     * de l'appel qui le demande : rejoué après une coupure, l'appel retrouve le même travail au
     * lieu d'en lancer un second. Tant qu'il tourne, le bail de celui qui délègue est prolongé.
     *
     * @return array{string, int, array<string, mixed>} le compte rendu, ce que le travail confié a
     *                                                  coûté, et où le retrouver
     *
     * @throws \DomainException quand la tâche ne peut pas être confiée
     */
    private function delegate(Run $run, AgentDefinition $agent, string $token, string $to, string $task): array
    {
        if (null !== $run->parentId || !$agent->delegation->allows($to)) {
            throw new \DomainException(\sprintf('Tu ne peux pas confier de tâche à « %s »', $to));
        }

        if ('' === trim($task)) {
            throw new \DomainException('Une tâche confiée dit ce qu\'il faut faire');
        }

        $entries = $this->store->entries($run->threadId);
        $key = \sprintf('delegated:%s:%d', $run->id, [] === $entries ? 0 : $entries[\count($entries) - 1]->sequence);
        $child = $this->store->runByKey($to, $key);

        if (null === $child) {
            $definition = $this->agents->get($to);
            $parent = $this->store->thread($run->threadId);
            $now = $this->clock->now();

            $child = $this->store->transactional(function () use ($definition, $to, $task, $run, $parent, $key, $now): Run {
                $thread = new Thread(self::newId(), $to, $parent?->subject, $parent?->owner, $now);
                $this->store->openThread($thread);

                $child = Run::pending(self::newId(), $thread->id, $to, $run->actor, $now, $key, $run->id);
                $this->store->createRun($child);
                $this->store->append($thread->id, $child->id, EntryKind::UserMessage, [
                    'message' => $this->transcript->record(Message::ofUser(trim($task))),
                ] + $this->contextOf($definition, $thread, $run->actor));

                return $child;
            });
        }

        // Chaque signe de vie du travail confié prolonge le bail de celui qui l'attend.
        $child = $this->drive($child->id, function () use ($run, $token): void {
            $this->store->keep($run, $token, $this->leaseEnd());
        });

        $report = '';
        foreach ($this->store->entries($child->threadId) as $entry) {
            if (EntryKind::AssistantMessage === $entry->kind && \is_string($entry->payload['message']['content'] ?? null) && '' !== $entry->payload['message']['content']) {
                $report = $entry->payload['message']['content'];
            }
        }

        $content = match ($child->status) {
            RunStatus::Completed => $report,
            RunStatus::LimitReached => \sprintf("L'agent « %s » s'est arrêté avant d'avoir fini : il a atteint un plafond. Son dernier mot :\n%s", $to, '' === $report ? '(rien)' : $report),
            default => \sprintf('L\'agent « %s » n\'a pas pu faire ce travail : %s', $to, $child->error ?? 'il ne l\'a pas terminé.'),
        };

        return [$content, $child->costMicros, ['child_run' => $child->id, 'child_thread' => $child->threadId]];
    }

    /**
     * Le carnet où un travail range ses notes. Rien, pour un agent sans mémoire ou un fil sans le
     * repère que sa mémoire réclame.
     */
    private function notebookOf(AgentDefinition $agent, Run $run): ?string
    {
        if (null === $agent->memory) {
            return null;
        }

        $thread = $this->store->thread($run->threadId);

        return null === $thread ? null : $agent->memory->notebookOf($thread);
    }

    /**
     * Ce que l'agent reçoit d'office avec une demande : le contexte du sujet, dit par
     * l'application, et le sommaire de ses notes.
     *
     * Les deux sont lus au moment où la demande est posée et enregistrés avec elle : le fil dit
     * ainsi ce que l'agent savait, et ce que le modèle relit ne change plus.
     *
     * @return array{briefing?: string, notes?: list<array{name: string, summary: string}>}
     */
    private function contextOf(AgentDefinition $agent, Thread $thread, Actor $actor): array
    {
        $context = [];
        $briefing = $agent->briefing;

        if (null !== $briefing) {
            // Sous l'identité de l'acteur : l'agent ne reçoit que ce que son acteur a le droit de lire.
            $said = $this->gate->during($actor, static fn (): ?string => $briefing->about($thread, $actor));

            if (null !== $said && '' !== trim($said)) {
                $context['briefing'] = trim($said);
            }
        }

        $notebook = $agent->memory?->notebookOf($thread);
        if (null !== $agent->memory && null !== $notebook) {
            $context['notes'] = $agent->memory->index($notebook);
        }

        return $context;
    }

    /**
     * Prend en charge un travail qui attend, pour rendre la décision de cette demande-là.
     *
     * @return array{Run, string, ToolCall} le travail, le jeton de son bail et l'appel en attente
     *
     * @throws UnknownRun      quand le travail n'existe pas
     * @throws UnknownApproval quand cette demande n'attend pas, ou plus, de décision
     */
    private function takeDecision(string $runId, int $request): array
    {
        $token = self::newId();
        $run = $this->store->claimWaiting($runId, $token, $this->clock->now(), $this->leaseEnd()) ?? throw $this->noApproval($runId, $request);
        $next = $this->transcript->nextToolCall($this->store->entries($run->threadId));

        if (null === $next || $next['request']?->sequence !== $request) {
            // Une autre décision est passée entre-temps, et le travail attend déjà autre chose :
            // il retourne à son attente, intact.
            $now = $this->clock->now();
            $this->store->release($run->awaitingApproval($now, $now->modify(\sprintf('+%d seconds', $this->agents->get($run->agent)->approval->seconds))), $token);

            throw UnknownApproval::of($runId, $request);
        }

        return [$run, $token, $next['call']];
    }

    /**
     * Annule un travail dont la décision attendue n'est jamais venue.
     *
     * Chaque appel resté sans réponse en reçoit une : un fil ne se laisse pas sur une question
     * ouverte, et une demande faite plus tard sur ce fil doit pouvoir le relire.
     */
    private function expire(string $runId): bool
    {
        $token = self::newId();
        $run = $this->store->claimWaiting($runId, $token, $this->clock->now(), $this->leaseEnd());

        if (null === $run) {
            return false;
        }

        try {
            $next = $this->transcript->nextToolCall($this->store->entries($run->threadId));

            if (null !== $next && null !== $next['request']) {
                $this->store->append($run->threadId, $run->id, EntryKind::ApprovalDecided, ['request' => $next['request']->sequence, 'decision' => 'expired'], $token);
                $this->answer($run, $token, $next['call'], \sprintf('Personne n\'a répondu à temps à la demande d\'accord pour l\'outil « %s ». Rien n\'a été fait.', $next['call']->getName()), ['failed' => true, 'expired' => true]);
            }

            while (null !== $next = $this->transcript->nextToolCall($this->store->entries($run->threadId))) {
                $this->answer($run, $token, $next['call'], \sprintf('Le travail a été annulé avant l\'appel de l\'outil « %s ». Rien n\'a été fait.', $next['call']->getName()), ['failed' => true, 'cancelled' => true]);
            }

            $run = $this->end($run->cancelled($this->clock->now()), $token);
        } catch (LeaseLost) {
            return false;
        }

        $this->events?->dispatch(new RunFinished($run));

        return true;
    }

    private function noApproval(string $runId, int $request): \RuntimeException
    {
        return null === $this->store->run($runId) ? UnknownRun::of($runId) : UnknownApproval::of($runId, $request);
    }

    private static function approval(Run $run, Entry $request, ToolCall $call): Approval
    {
        return new Approval(
            $run->id,
            $run->threadId,
            $request->sequence,
            $call->getName(),
            $call->getArguments(),
            $request->createdAt,
            $run->waitsUntil ?? $request->createdAt,
            \is_string($request->payload['gesture'] ?? null) ? $request->payload['gesture'] : null,
        );
    }

    private static function needsApproval(AgentDefinition $agent, ToolCall $call): bool
    {
        foreach ($agent->toolbox->getTools() as $tool) {
            if ($tool->getName() === $call->getName()) {
                return $agent->approval->covers($tool);
            }
        }

        return false;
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

    /**
     * Ce que la consigne dit des outils qui attendent une personne. Rien, quand aucun n'attend.
     *
     * @param list<Tool> $tools les outils offerts au modèle
     */
    private static function approvalNote(AgentDefinition $agent, array $tools): string
    {
        $names = [];
        foreach ($tools as $tool) {
            // Les outils du moteur ne touchent pas aux données de l'application : ils n'attendent personne.
            if (!$agent->owns($tool->getName()) && $agent->approval->covers($tool)) {
                $names[] = $tool->getName();
            }
        }

        if ([] === $names) {
            return '';
        }

        return "\n\nCes outils ne partent qu'avec l'accord d'une personne : ".implode(', ', $names).'.'
            ."\nAppelle-les comme les autres, sans demander d'abord la permission dans ta réponse : le travail s'arrête, la personne voit le geste proposé et décide."
            ."\nSi elle refuse, le résultat de l'outil te le dit : n'insiste pas.";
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
        if ($agent->owns($call->getName())) {
            return true;
        }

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
