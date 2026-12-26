<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Schedule;

use ArnaudMoncondhuy\Synapse\ActsForAccount;
use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\Initiatives;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskDelivery;
use ArnaudMoncondhuy\Synapse\TaskPasses;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Uid\Uuid;

/**
 * Passe ce qui est dû : les tâches que l'assistant a posées et dont l'heure est venue, puis les
 * tâches horloge déclarées dont l'application donne l'exécutant.
 *
 * Une tâche posée par l'assistant passe au nom de la personne qui l'a posée, avec les droits
 * qu'elle prête et seulement pour lire, comme un réveil : elle ne voit donc jamais l'outil qui
 * pose une tâche, et ne peut pas en poser d'autres. Elle cherche sur internet par l'outil de
 * recherche quand l'application l'offre, jamais autrement. Ce qu'elle dit arrive dans sa conversation ;
 * quand celle-ci n'existe plus, est à la corbeille ou attend un accord, dans une conversation
 * neuve. Chaque passage s'inscrit au journal des initiatives.
 *
 * Une tâche n'est faite qu'une fois par heure prévue : elle est prise ({@see ScheduledTasks::claim()},
 * {@see TaskPasses::claim()}) avant de partir, et un passage qui se chevauche avec un autre ne la
 * reprend pas. Une tâche prise puis interrompue par une panne du serveur ne repart pas : mieux
 * vaut une fois de moins qu'une fois de trop.
 */
final readonly class DueTasks
{
    /** Ce que répond l'assistant quand rien ne mérite d'être dit, suivi de sa raison. */
    public const string SILENCE = '[rien]';

    public const string RULE = <<<'TXT'
        Tu fais maintenant, seul, une tâche que tu t'étais donnée plus tôt avec la personne : la personne n'est pas là pour te répondre, et tu ne peux que lire. Fais ce que dit la tâche et écris-lui directement ce que tu as trouvé, en peu de mots. Si la tâche dit de ne parler que dans un cas qui n'arrive pas, réponds seulement « [rien] » suivi, sur la même ligne, de la raison en quelques mots.
        TXT;

    /** Une tâche déclarée qui n'est jamais passée ne part pour une heure prévue que si elle est toute proche. */
    public const int FIRST_PASS_WINDOW = 120;

    /** Le plus de tâches posées qu'un passage fait d'un coup. */
    public const int BATCH = 20;

    /**
     * @param class-string<Purpose>  $purposes     l'énumération des usages de l'application
     * @param string|null            $purpose      la valeur de l'usage sous lequel toute tâche posée passe ; nul, celui de la réponse qui l'a posée
     * @param string                 $instructions la consigne de l'application pour une tâche qui passe
     * @param iterable<TaskDelivery> $deliveries   ce qui prévient la personne, en plus de sa conversation
     */
    public function __construct(
        private ScheduledTasks $scheduled,
        private TaskPasses $passes,
        private TaskBook $book,
        private Assistant $assistant,
        private Chat $chat,
        private Conversations $conversations,
        private Initiatives $journal,
        private ClockInterface $clock,
        private Timing $timing,
        private string $purposes,
        private ?string $purpose = null,
        private string $instructions = '',
        private iterable $deliveries = [],
        private ?LoggerInterface $logger = null,
        private ?ActsForAccount $acting = null,
        private Brief $brief = new Brief(),
    ) {
    }

    /**
     * Fait passer ce qui est dû.
     *
     * @phpstan-impure
     *
     * @return list<array{task: string, account: ?string, outcome: string, reason: ?string, failed: bool}>
     */
    public function run(): array
    {
        $done = [];

        foreach ($this->scheduled->due($this->clock->now(), self::BATCH) as $task) {
            $initiative = $this->posed($task);

            if (null !== $initiative) {
                $done[] = ['task' => $task->title, 'account' => $task->account, 'outcome' => $initiative->outcome->label(), 'reason' => $initiative->reason, 'failed' => InitiativeOutcome::Failed === $initiative->outcome];
            }
        }

        foreach ($this->book->all() as $task) {
            $passed = $this->declared($task);

            if (null !== $passed) {
                $done[] = $passed;
            }
        }

        return $done;
    }

    /**
     * Une tâche posée par l'assistant, quand elle est prise par ce passage-ci.
     */
    private function posed(ScheduledTask $task): ?Initiative
    {
        $due = $task->nextAt;
        $now = $this->clock->now();

        if (null === $due) {
            return null;
        }

        $conversation = null === $task->conversation ? null : $this->conversations->find($task->conversation);

        // Une réponse qui se fait dans le fil passe d'abord ; la tâche repassera à la minute suivante.
        if (null !== $conversation && $this->chat->answeringNow($conversation)) {
            return null;
        }

        $next = null === $task->every ? null : $this->timing->following($due, $task->every, $now);

        if (!$this->scheduled->claim($task->id, $due, $next, $now)) {
            return null;
        }

        $initiative = null === $this->acting
            ? $this->pass($task, $conversation, $now)
            : $this->acting->run($task->account, fn (): Initiative => $this->pass($task, $conversation, $now));
        $this->journal->add($initiative);
        $this->scheduled->finish($task->id, $initiative->outcome);

        return $initiative;
    }

    private function pass(ScheduledTask $task, ?Conversation $conversation, \DateTimeImmutable $now): Initiative
    {
        $id = Uuid::v7()->toRfc4122();
        $name = mb_substr($task->title, 0, 64);
        $purpose = ($this->purposes)::tryFrom($this->purpose ?? $task->purpose);

        if (!$purpose instanceof Purpose) {
            return $this->failed($id, $name, $task, $now, null, 'l\'application n\'a plus la tâche où cela avait été programmé', null);
        }

        $run = Uuid::v7()->toRfc4122();
        $rule = $this->brief->own('Consigne d\'une tâche à heure dite', self::RULE);
        $instructions = '' === trim($this->instructions) ? $rule : $this->brief->own('Consigne de l\'application pour ses tâches', $this->instructions)."\n\n".$rule;
        $brief = $this->brief->own('La tâche à faire', \sprintf(
            "La tâche, programmée %s : « %s ».\nCe qu'il faut faire : %s\nNous sommes %s.",
            $this->timing->moment($task->createdAt, $now),
            $task->title,
            $task->instruction,
            $this->timing->moment($now, $now),
        ));
        $usable = null !== $conversation && $conversation->account === $task->account && $this->chat->canPost($conversation) ? $conversation : null;

        try {
            $text = trim($this->assistant->answer(
                $purpose,
                new MessageBag(Message::forSystem($instructions), Message::ofUser($brief)),
                new CallContext(account: $task->account, subject: $task->subject, run: $run, conversation: $usable?->id, background: true),
                $this->assistant->searchThroughTool(),
            )->text());
        } catch (CeilingReached $ceiling) {
            return new Initiative($id, $name, $task->account, $now, InitiativeOutcome::Braked, reason: mb_substr($ceiling->getMessage(), 0, Initiative::REASON_LENGTH), run: $run);
        } catch (\Throwable $failure) {
            return $this->failed($id, $name, $task, $now, $run, 'l\'assistant n\'a pas répondu', $failure);
        }

        if ('' === $text || str_starts_with(mb_strtolower($text), self::SILENCE)) {
            $reason = trim(mb_substr($text, mb_strlen(self::SILENCE)), " \t\n:—-.");

            return new Initiative($id, $name, $task->account, $now, InitiativeOutcome::Silent, reason: '' === $reason ? null : mb_substr($reason, 0, Initiative::REASON_LENGTH), run: $run);
        }

        $initiative = new Initiative($id, $name, $task->account, $now, InitiativeOutcome::Spoke, said: $text, run: $run);

        try {
            $thread = $usable ?? $this->chat->openTitled($purpose, $task->account, $task->subject, 'Programmé : '.$task->title);
            $thread = $this->chat->post($thread, \sprintf("**Programmé : %s**\n\n%s", $task->title, $text));
        } catch (\Throwable $failure) {
            return $this->failed($id, $name, $task, $now, $run, 'ce qu\'il avait à dire n\'a pas pu être remis', $failure);
        }

        foreach ($this->deliveries as $delivery) {
            try {
                $delivery->deliver($task, $text, $thread, $initiative);
            } catch (\Throwable $failure) {
                $this->logger?->error('Une tâche n\'a pas pu prévenir la personne.', ['task' => $task->id, 'exception' => $failure]);
            }
        }

        return $initiative;
    }

    /**
     * Une tâche déclarée dont l'application donne l'exécutant, quand l'heure prévue par l'une de
     * ses horloges est passée sans elle.
     *
     * @return array{task: string, account: ?string, outcome: string, reason: ?string, failed: bool}|null
     */
    private function declared(Task $task): ?array
    {
        $runner = $this->book->runnerOf($task->name);

        if (null === $runner) {
            return null;
        }

        $now = $this->clock->now();
        $last = $this->passes->last($task->name);
        $slot = null;

        foreach ($task->clockTriggers() as $trigger) {
            $previous = $this->timing->previous($trigger, $now);

            if (null !== $previous && (null === $slot || $previous > $slot)) {
                $slot = $previous;
            }
        }

        if (null === $slot || (null !== $last && $slot <= $last->slot) || (null === $last && $slot->getTimestamp() < $now->getTimestamp() - self::FIRST_PASS_WINDOW)) {
            return null;
        }

        if (!$this->passes->claim($task->name, $slot, $now)) {
            return null;
        }

        try {
            $runner->run($slot);
        } catch (\Throwable $failure) {
            $this->logger?->error('Une tâche déclarée a échoué.', ['task' => $task->name, 'exception' => $failure]);
            $this->passes->finish($task->name, $slot, false);

            return ['task' => $task->title(), 'account' => null, 'outcome' => InitiativeOutcome::Failed->label(), 'reason' => 'son exécutant a échoué', 'failed' => true];
        }

        $this->passes->finish($task->name, $slot, true);

        return ['task' => $task->title(), 'account' => null, 'outcome' => 'Faite', 'reason' => null, 'failed' => false];
    }

    private function failed(string $id, string $name, ScheduledTask $task, \DateTimeImmutable $now, ?string $run, string $reason, ?\Throwable $failure): Initiative
    {
        $this->logger?->error('Ce que l\'assistant avait programmé a échoué.', ['task' => $task->id, 'account' => $task->account, 'exception' => $failure]);

        return new Initiative($id, $name, $task->account, $now, InitiativeOutcome::Failed, reason: $reason, run: $run);
    }
}
