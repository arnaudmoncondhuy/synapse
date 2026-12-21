<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\Checkpoint;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\Step;
use ArnaudMoncondhuy\Synapse\Agent\Text;
use ArnaudMoncondhuy\Synapse\AnswerQueue;
use ArnaudMoncondhuy\Synapse\AnswerRequest;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Memories;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ReferencedFile;
use ArnaudMoncondhuy\Synapse\ReferencedFiles;
use ArnaudMoncondhuy\Synapse\UncleanableImage;
use ArnaudMoncondhuy\Synapse\WebSource;
use Psr\Clock\ClockInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\Uid\Uuid;

/**
 * Les fils de discussion : chaque message de la personne reçoit sa réponse, et tout ce qui
 * s'échange se garde.
 *
 * Le message de la personne se garde avant que la réponse ne parte : une réponse qui échoue ne le
 * perd pas. La réponse se garde quand elle est finie, avec les appels d'outils qu'elle a faits ;
 * arrêtée sur des gestes, elle se garde aussi, de quoi la reprendre plus tard, même après un
 * rechargement de la page. Un nouveau message de la personne, envoyé pendant qu'un geste attend
 * son accord, vaut refus de ce geste.
 *
 * Quand un fil devient long, ses messages anciens se résument, si l'application a nommé l'usage
 * qui résume ; sinon ils ne sont plus montrés au modèle, qui le sait.
 *
 * Avec une {@see AnswerQueue}, la réponse peut se faire ailleurs que dans la requête : le message
 * se garde, la réponse est confiée ({@see sayLater()}, {@see decideLater()}, {@see retryLater()}),
 * l'autre processus la donne ({@see answerQueued()}) et l'écrit dans le fil, et la requête suit le
 * fil jusqu'à ce qu'elle y soit ({@see follow()}). Ce qui part au modèle passe d'abord, s'il y en
 * a une, par la {@see ChatPreparation} de l'application.
 */
final readonly class Chat
{
    public const string RECALLING = 'Je relis le début de la conversation';

    public const string MEMORY_HEADING = 'Ce qui a été retenu, et que tu dois prendre pour acquis :';

    public const string MEMORY_CONTRARY = 'Si la personne dit maintenant le contraire d\'une note, c\'est elle qui a raison : dis-le, et propose de retenir la nouvelle version. Ne propose pas de retenir ce qui est déjà noté.';

    public const string SUMMARY_HEADING = 'Résumé du début de la conversation, que tu ne vois plus :';

    public const string UNSEEN_FILES = 'Pièces jointes du début de la conversation, que tu ne vois plus et que l\'outil read_attachment peut te remettre si la question en a besoin :';

    /** Ce que le fil dit faire entre la demande d'arrêt et l'arrêt lui-même. */
    public const string STOPPING = 'J\'arrête la réponse';

    /** La fin d'une réponse arrêtée, telle qu'elle reste dans le fil. */
    public const string STOPPED = 'Réponse arrêtée à la demande de la personne.';

    /** Une réponse qui n'a rien dit depuis ce temps n'est plus en cours : son processus a disparu. */
    public const int GONE_AFTER = 600;

    /** Le temps, en secondes, entre deux regards sur une demande d'arrêt pendant que le texte arrive. */
    private const float STOP_WATCH = 0.5;

    /** Ce que le fil dit faire entre le moment où la réponse est confiée et celui où elle commence. */
    public const string WAITING = 'Votre message attend sa réponse';

    /** Le temps, en microsecondes, entre deux regards sur un fil qu'on suit. */
    private const int FOLLOW_EVERY = 400_000;

    public const string FORGOTTEN = 'Le début de cette conversation, trop long, ne t\'est plus montré. Si la personne y fait allusion, dis-lui que tu ne le vois plus et demande-lui de le redire.';

    /**
     * @param class-string<Purpose> $purposes
     */
    public function __construct(
        private Assistant $assistant,
        private Conversations $conversations,
        private ClockInterface $clock,
        private string $purposes,
        private ?Summarizer $summarizer = null,
        private ?Memories $memories = null,
        private ?Features $features = null,
        private ?ReferencedFiles $referenced = null,
        private ?AnswerQueue $queue = null,
        private ?ChatPreparation $preparation = null,
    ) {
    }

    /**
     * Si les réponses se font ailleurs que dans la requête : l'application a une file.
     */
    public function answersLater(): bool
    {
        return null !== $this->queue;
    }

    public function open(Purpose $purpose, ?string $account, ?string $subject = null): Conversation
    {
        $now = $this->clock->now();
        $conversation = new Conversation(Uuid::v7()->toRfc4122(), $account, $subject, (string) $purpose->value, '', $now, $now);
        $this->conversations->add($conversation);

        return $conversation;
    }

    /**
     * La personne a vu la dernière réponse du fil.
     */
    public function markRead(Conversation $conversation): Conversation
    {
        $current = $this->current($conversation);

        if (!$current->hasUnread()) {
            return $current;
        }

        $read = $current->read();
        $this->conversations->update($read);

        return $read;
    }

    /**
     * Le fil, s'il appartient à ce compte.
     */
    public function find(string $id, ?string $account): ?Conversation
    {
        $conversation = $this->conversations->find($id);

        return null === $conversation || $conversation->account !== $account ? null : $conversation;
    }

    /**
     * Les fils de ce compte sur ce sujet — nul, ceux qui ne parlent d'aucune fiche —, hors de la
     * corbeille, le plus récemment actif d'abord.
     *
     * @return list<Conversation>
     */
    public function latest(?string $account, ?string $subject = null, int $limit = 50): array
    {
        return $this->conversations->latest($account, $subject, $limit);
    }

    /**
     * Les fils de ce compte sur ce sujet dont le titre ou un message contient ces mots ; sans
     * mots, tous, le plus récemment actif d'abord. Avec la corbeille, ceux qui y sont.
     *
     * @return list<Conversation>
     */
    public function search(?string $account, ?string $subject, string $words, int $limit = 50, int $offset = 0, bool $trashed = false): array
    {
        return $this->conversations->search($account, $subject, $words, $limit, $offset, $trashed);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }

    /**
     * @param bool $files avec le contenu des pièces jointes ; sans lui, elles ne gardent que leur nom et leur type
     *
     * @return list<ConversationMessage>
     */
    public function messages(Conversation $conversation, bool $files = true): array
    {
        return $this->conversations->messages($conversation->id, 0, $files);
    }

    public function attachment(Conversation $conversation, string $message, int $place): ?ConversationAttachment
    {
        return $this->conversations->attachment($conversation->id, $message, $place);
    }

    public function rename(Conversation $conversation, string $title): Conversation
    {
        $renamed = $this->current($conversation)->titled(mb_substr(trim($title), 0, Conversation::TITLE_LENGTH));
        $this->conversations->update($renamed);

        return $renamed;
    }

    /**
     * Le fil répond désormais à cette allure, ou à celle de son usage quand elle est nulle.
     */
    public function pace(Conversation $conversation, ?string $pace): Conversation
    {
        $current = $this->current($conversation);

        if ($current->pace === $pace) {
            return $current;
        }

        $paced = $current->pacing($pace);
        $this->conversations->update($paced);

        return $paced;
    }

    public function trash(Conversation $conversation): Conversation
    {
        $trashed = $this->current($conversation)->trashed($this->clock->now());
        $this->conversations->update($trashed);

        return $trashed;
    }

    public function restore(Conversation $conversation): Conversation
    {
        $restored = $this->current($conversation)->trashed(null);
        $this->conversations->update($restored);

        return $restored;
    }

    public function remove(Conversation $conversation): void
    {
        $this->conversations->remove($conversation->id);
    }

    /**
     * Ce que la personne lit d'un outil : l'étape qu'il déclare.
     */
    public function stepOf(string $tool): string
    {
        return $this->assistant->stepOf($tool);
    }

    /**
     * Si le fil peut recevoir un message de l'assistant qui ne répond à rien : aucune réponse ne
     * s'y fait ni n'y attend un accord, et il n'est pas à la corbeille.
     */
    public function canPost(Conversation $conversation): bool
    {
        return null === $conversation->paused && null === $conversation->trashedAt && !$this->answeringNow($conversation);
    }

    /**
     * Pose dans le fil un message de l'assistant qui ne répond à rien — ce qu'une tâche qu'il
     * s'était donnée a trouvé —, et le marque comme non lu.
     *
     * @throws \LogicException quand le fil ne peut pas le recevoir ({@see canPost()}) : le message couperait une réponse
     */
    public function post(Conversation $conversation, string $text): Conversation
    {
        $conversation = $this->current($conversation);

        if (!$this->canPost($conversation)) {
            throw new \LogicException('Ce fil a une réponse en cours ou en attente : un message de l\'assistant la couperait.');
        }

        $stored = $this->conversations->messages($conversation->id, 0, false);
        $position = [] === $stored ? 0 : $stored[\count($stored) - 1]->position + 1;
        $row = $this->row($conversation, $position, Message::ofAssistant($text));

        if (null === $row) {
            return $conversation;
        }

        $this->conversations->replaceFrom($conversation->id, $position, [$row]);
        $now = $this->clock->now();
        $conversation = ('' === $conversation->title ? $conversation->titled(Title::from($text)) : $conversation)->activeAt($now)->unread($now);
        $this->conversations->update($conversation);

        return $conversation;
    }

    /**
     * Ouvre un fil neuf, déjà nommé.
     */
    public function openTitled(Purpose $purpose, ?string $account, ?string $subject, string $title): Conversation
    {
        $now = $this->clock->now();
        $conversation = new Conversation(Uuid::v7()->toRfc4122(), $account, $subject, (string) $purpose->value, mb_substr($title, 0, Conversation::TITLE_LENGTH), $now, $now);
        $this->conversations->add($conversation);

        return $conversation;
    }

    /**
     * Une réponse est en train de se faire dans ce fil, ailleurs que dans cette requête peut-être.
     */
    public function answeringNow(Conversation $conversation): bool
    {
        return null !== $conversation->doing
            && null !== $conversation->doingSince
            && $this->clock->now()->getTimestamp() - $conversation->doingSince->getTimestamp() < self::GONE_AFTER;
    }

    /**
     * Demande l'arrêt de la réponse en cours dans ce fil. Elle s'arrête à son prochain pas, garde ce
     * qu'elle a fait et le texte déjà écrit.
     *
     * @return bool faux quand aucune réponse n'était en cours
     */
    public function stop(Conversation $conversation): bool
    {
        $conversation = $this->current($conversation);

        if (!$this->answeringNow($conversation)) {
            return false;
        }

        $this->conversations->update($conversation->doing(self::STOPPING, $conversation->doingSince));

        return true;
    }

    /**
     * Refait la réponse au dernier message de la personne : ce qui le suivait s'efface.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     *
     * @throws \LogicException quand le fil n'a pas de message de la personne, qu'il attend un accord ou qu'une réponse s'y fait déjà
     * @throws RetiredPurpose  quand le fil garde un usage que l'application ne déclare plus, et qu'elle ne lui en donne pas d'autre
     */
    public function retry(Conversation $conversation, string $instructions = '', array $capabilities = [], ?array $tools = null, ?Purpose $purpose = null): \Generator
    {
        return yield from $this->retrying($this->current($conversation), $instructions, $capabilities, $tools, $purpose, false);
    }

    /**
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     */
    private function retrying(Conversation $conversation, string $instructions, array $capabilities, ?array $tools, ?Purpose $purpose, bool $away): \Generator
    {
        $conversation = $this->serve($conversation, $purpose);

        if (null !== $conversation->paused || (!$away && $this->answeringNow($conversation))) {
            throw new \LogicException('Ce fil a une réponse en cours ou en attente : il n\'y a rien à refaire.');
        }

        $asked = $this->lastAsked($conversation) ?? throw new \LogicException('Ce fil n\'a aucun message de la personne à qui répondre.');

        $purpose = $this->purposeOf($conversation);
        $this->conversations->replaceFrom($conversation->id, $asked->position + 1, []);
        $conversation = $conversation->activeAt($this->clock->now())->failing(null);
        $this->conversations->update($conversation);

        $assistant = $this->assistant;
        $start = static function (MessageBag $messages, CallContext $context) use ($assistant, $purpose, $capabilities, $tools): \Generator {
            return $assistant->answerLive($purpose, $messages, $context, $capabilities, $tools);
        };

        return yield from $this->answering($conversation, $asked->position + 1, $instructions, $start, null, $away);
    }

    private function lastAsked(Conversation $conversation): ?ConversationMessage
    {
        $asked = null;

        foreach ($this->conversations->messages($conversation->id, 0, false) as $message) {
            if (MessageRole::User === $message->role) {
                $asked = $message;
            }
        }

        return $asked;
    }

    /**
     * La personne dit quelque chose ; la réponse se donne en direct, et se garde.
     *
     * @param string            $instructions la consigne de l'application pour cette réponse
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     * @param Purpose|null      $purpose      l'usage que l'application donne aujourd'hui à ce fil ; il remplace celui qu'il gardait
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     *
     * @throws NoSettings
     * @throws UncleanableImage
     * @throws RetiredPurpose   quand le fil garde un usage que l'application ne déclare plus, et qu'elle ne lui en donne pas d'autre
     */
    public function say(Conversation $conversation, string|UserMessage $said, string $instructions = '', array $capabilities = [], ?array $tools = null, ?Purpose $purpose = null): \Generator
    {
        [$conversation, $from] = $this->kept($conversation, $said, $purpose);

        return yield from $this->answerTo($conversation, $from, $instructions, $capabilities, $tools, false);
    }

    /**
     * Garde le message de la personne, et confie la réponse à la file de l'application : elle se
     * fera dans un autre processus, qui l'écrira dans le fil. Le fil dit qu'elle attend.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return AnswerRequest ce qui a été confié, de quoi suivre la réponse ({@see follow()})
     *
     * @throws AnswerFailed    quand une réponse se fait déjà dans ce fil
     * @throws \LogicException quand l'application n'a pas de file
     * @throws RetiredPurpose
     */
    public function sayLater(Conversation $conversation, string|UserMessage $said, string $instructions = '', array $capabilities = [], ?array $tools = null, ?Purpose $purpose = null): AnswerRequest
    {
        $this->queueOrFail();

        if ($this->answeringNow($this->current($conversation))) {
            throw new AnswerFailed(AnswerFailed::BUSY);
        }

        [$conversation, $from] = $this->kept($conversation, $said, $purpose);

        return $this->hand($conversation, new AnswerRequest($conversation->id, AnswerRequest::SAY, $from, $instructions, $capabilities, $tools, null === $purpose ? null : (string) $purpose->value));
    }

    /**
     * Confie à la file la reprise de la réponse arrêtée sur des gestes, avec ce que la personne en
     * a décidé.
     *
     * @param array<string, bool> $decisions
     *
     * @throws AnswerFailed    quand une réponse se fait déjà dans ce fil
     * @throws \LogicException quand l'application n'a pas de file, que le fil n'attend aucun accord, ou qu'un geste reste sans décision
     */
    public function decideLater(Conversation $conversation, array $decisions, string $instructions = '', ?Purpose $purpose = null): AnswerRequest
    {
        $this->queueOrFail();
        $conversation = $this->serve($this->current($conversation), $purpose);

        if ($this->answeringNow($conversation)) {
            throw new AnswerFailed(AnswerFailed::BUSY);
        }

        $paused = $conversation->paused ?? throw new \LogicException('Ce fil n\'attend l\'accord de personne.');

        foreach (PausedAnswer::pending($paused) as $gesture) {
            if (!\array_key_exists($gesture->id(), $decisions)) {
                throw new \LogicException(\sprintf('Le geste « %s » attend encore une décision.', $gesture->description));
            }
        }

        return $this->hand($conversation, new AnswerRequest($conversation->id, AnswerRequest::DECIDE, PausedAnswer::from($paused), $instructions, [], null, null === $purpose ? null : (string) $purpose->value, $decisions));
    }

    /**
     * Confie à la file la réponse refaite au dernier message de la personne.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @throws AnswerFailed    quand une réponse se fait déjà dans ce fil
     * @throws \LogicException quand l'application n'a pas de file, que le fil attend un accord ou n'a pas de message de la personne
     */
    public function retryLater(Conversation $conversation, string $instructions = '', array $capabilities = [], ?array $tools = null, ?Purpose $purpose = null): AnswerRequest
    {
        $this->queueOrFail();
        $conversation = $this->serve($this->current($conversation), $purpose);

        if ($this->answeringNow($conversation)) {
            throw new AnswerFailed(AnswerFailed::BUSY);
        }

        if (null !== $conversation->paused) {
            throw new \LogicException('Ce fil a une réponse en attente : il n\'y a rien à refaire.');
        }

        $asked = $this->lastAsked($conversation) ?? throw new \LogicException('Ce fil n\'a aucun message de la personne à qui répondre.');

        return $this->hand($conversation, new AnswerRequest($conversation->id, AnswerRequest::RETRY, $asked->position + 1, $instructions, $capabilities, $tools, null === $purpose ? null : (string) $purpose->value));
    }

    /**
     * Donne la réponse confiée, dans le processus qui la reçoit, et l'écrit dans le fil. Les droits
     * sont ceux du compte du fil, tels que l'application les prête. Une demande d'arrêt arrivée
     * avant qu'elle commence l'arrête aussitôt.
     *
     * @throws \LogicException quand le fil n'existe plus
     * @throws \Throwable      ce qui a empêché la réponse : à dire à la personne par {@see failed()}
     */
    public function answerQueued(AnswerRequest $request): Answer
    {
        $conversation = $this->conversations->find($request->conversation) ?? throw new \LogicException(\sprintf('Le fil « %s » n\'existe plus.', $request->conversation));
        $purpose = null === $request->purpose ? null : ($this->purposes)::tryFrom($request->purpose);
        $conversation = $this->serve($conversation, $purpose);

        if (self::STOPPING === $conversation->doing) {
            $this->conversations->update($conversation->doing(null, null));
            $context = new CallContext($conversation->account, $conversation->subject, null, $conversation->id);

            return AnswerRequest::DECIDE === $request->kind
                ? new Answer(Ending::Stopped, null, new MessageBag(), new MessageBag(), $this->purposeOf($conversation), $context)
                : $this->stopped($conversation, $request->from, '', new MessageBag(), $context);
        }

        // Le fil dit travailler dès que la réponse commence : qui le suit sait qu'elle n'est pas finie.
        $conversation = $conversation->doing(Step::THINKING, $this->clock->now());
        $this->conversations->update($conversation);

        $live = match ($request->kind) {
            AnswerRequest::DECIDE => $this->deciding($conversation, $request->decisions, $request->instructions, true),
            AnswerRequest::RETRY => $this->retrying($conversation, $request->instructions, $request->capabilities, $request->tools, null, true),
            default => $this->answerTo($conversation, $request->from, $request->instructions, $request->capabilities, $request->tools, true),
        };

        foreach ($live as $ignored) {
            // La réponse s'écrit dans le fil à mesure ; elle entière est le retour du générateur.
        }

        return $live->getReturn();
    }

    /**
     * La réponse confiée n'a pas pu se faire : le fil le dit à qui le suit, par cette phrase.
     */
    public function failed(AnswerRequest $request, string $sentence): void
    {
        $conversation = $this->conversations->find($request->conversation);

        if (null !== $conversation) {
            $this->conversations->update($conversation->doing(null, null)->failing($sentence)->unread($this->clock->now()));
        }
    }

    /**
     * Suit le fil où la réponse confiée se fait : chaque étape qu'il dit, puis le texte de la
     * réponse une fois écrite, comme une réponse donnée en direct. Le fil se relit quelques fois par
     * seconde.
     *
     * @param (\Closure(): void)|null $wait ce qui attend entre deux regards
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     *
     * @throws AnswerFailed quand la réponse n'a pas pu se faire, ou que son processus a disparu
     */
    public function follow(AnswerRequest $request, ?\Closure $wait = null): \Generator
    {
        $wait ??= static function (): void {
            usleep(self::FOLLOW_EVERY);
        };
        $shown = null;

        while (true) {
            $current = $this->conversations->find($request->conversation) ?? throw new AnswerFailed(AnswerFailed::GONE);

            if (null === $current->doing) {
                break;
            }

            if (!$this->answeringNow($current)) {
                throw new AnswerFailed(AnswerFailed::GONE);
            }

            if ($current->doing !== $shown) {
                $shown = $current->doing;

                yield new Step($shown);
            }

            $wait();
        }

        if (null !== $current->failure) {
            throw new AnswerFailed($current->failure);
        }

        return yield from $this->written($current, $request->from);
    }

    /**
     * La réponse telle que le fil la garde, à partir de sa place : son texte, ses gestes en attente,
     * ses appels d'outils et le tour qui l'a faite.
     *
     * @return \Generator<int, Text, mixed, Answer>
     */
    private function written(Conversation $conversation, int $from): \Generator
    {
        $text = '';
        $run = null;
        $made = [];
        $last = null;

        foreach ($this->conversations->messages($conversation->id, $from, false) as $row) {
            $last = $row;

            if (MessageRole::Tool === $row->role) {
                $call = $row->content['call'] ?? null;
                $made[] = \is_array($call) && \is_string($call['name'] ?? null) ? $call['name'] : '';

                continue;
            }

            if (MessageRole::Assistant === $row->role) {
                $readable = MessageCodec::readable($row->role, $row->content);
                $text = '' === trim($readable) ? $text : $readable;
                $run = \is_string($row->content['run'] ?? null) ? $row->content['run'] : $run;
            }
        }

        if (null === $conversation->paused && null !== $last && MessageRole::Tool === $last->role && \is_string($last->content['result'] ?? null)) {
            $text = $last->content['result'];
        }

        $ending = match (true) {
            null !== $conversation->paused => Ending::AwaitingApproval,
            str_ends_with(trim($text), '_'.self::STOPPED.'_') => Ending::Stopped,
            default => Ending::Answered,
        };

        if ('' !== $text) {
            yield new Text($text);
        }

        return new Answer(
            $ending,
            new TextResult($text),
            new MessageBag(),
            new MessageBag(),
            $this->purposeOf($conversation),
            new CallContext($conversation->account, $conversation->subject, $run, $conversation->id),
            null === $conversation->paused ? [] : PausedAnswer::pending($conversation->paused),
            $made,
        );
    }

    private function queueOrFail(): AnswerQueue
    {
        return $this->queue ?? throw new \LogicException('Cette application n\'a pas de file pour ses réponses : réglez synapse.answer_queue.');
    }

    private function hand(Conversation $conversation, AnswerRequest $request): AnswerRequest
    {
        $this->conversations->update($this->current($conversation)->doing(self::WAITING, $this->clock->now())->failing(null));

        try {
            $this->queueOrFail()->queue($request);
        } catch (\Throwable $failure) {
            $this->conversations->update($this->current($conversation)->doing(null, null));

            throw $failure;
        }

        return $request;
    }

    /**
     * Garde le message de la personne à la suite du fil.
     *
     * @return array{Conversation, int} le fil, et la place où sa réponse commencera
     */
    private function kept(Conversation $conversation, string|UserMessage $said, ?Purpose $purpose): array
    {
        $conversation = $this->serve($this->current($conversation), $purpose);
        // Un fil qui ne sait plus qui répond ne garde pas le message qu'il ne pourra pas servir.
        $this->purposeOf($conversation);

        if (null !== $conversation->paused) {
            $conversation = $this->refuseWaiting($conversation);
        }

        $stored = $this->conversations->messages($conversation->id);
        $position = [] === $stored ? 0 : $stored[\count($stored) - 1]->position + 1;
        $message = $said instanceof UserMessage ? $said : Message::ofUser($said);
        $row = $this->row($conversation, $position, $message);
        \assert(null !== $row);
        $this->conversations->replaceFrom($conversation->id, $position, [$row]);

        if ('' === $conversation->title) {
            $conversation = $conversation->titled(Title::from(MessageCodec::readable($row->role, $row->content)));
        }

        $conversation = $conversation->activeAt($this->clock->now())->failing(null);
        $this->conversations->update($conversation);

        return [$conversation, $position + 1];
    }

    /**
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     */
    private function answerTo(Conversation $conversation, int $from, string $instructions, array $capabilities, ?array $tools, bool $away): \Generator
    {
        $conversation = yield from $this->recall($conversation);
        $purpose = $this->purposeOf($conversation);

        $assistant = $this->assistant;
        $start = static function (MessageBag $messages, CallContext $context) use ($assistant, $purpose, $capabilities, $tools): \Generator {
            return $assistant->answerLive($purpose, $messages, $context, $capabilities, $tools);
        };

        return yield from $this->answering($conversation, $from, $instructions, $start, null, $away);
    }

    /**
     * Reprend la réponse arrêtée sur des gestes, avec ce que la personne en a décidé.
     *
     * @param array<string, bool> $decisions pour chaque geste en attente, par son identifiant : accepté ou non
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     *
     * @throws \LogicException quand le fil n'attend aucun accord, ou qu'un geste reste sans décision
     * @throws RetiredPurpose  quand le fil garde un usage que l'application ne déclare plus, et qu'elle ne lui en donne pas d'autre
     */
    public function decide(Conversation $conversation, array $decisions, string $instructions = '', ?Purpose $purpose = null): \Generator
    {
        return yield from $this->deciding($this->serve($this->current($conversation), $purpose), $decisions, $instructions, false);
    }

    /**
     * @param array<string, bool> $decisions
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     */
    private function deciding(Conversation $conversation, array $decisions, string $instructions, bool $away): \Generator
    {
        $paused = $conversation->paused ?? throw new \LogicException('Ce fil n\'attend l\'accord de personne.');
        $from = PausedAnswer::from($paused);
        $purpose = $this->purposeOf($conversation);
        $conversation = $conversation->activeAt($this->clock->now())->failing(null);

        // Le fil n'attend plus d'accord dès que la décision est prise : un second clic n'y trouve
        // plus rien à accepter. Si la reprise échoue avant d'avoir fait les gestes, l'attente revient.
        $this->conversations->update($conversation->paused(null));

        $answer = yield from $this->answering($conversation->paused(null), $from, $instructions, function (MessageBag $messages, CallContext $context, array $positions) use ($paused, $from, $purpose, $decisions): \Generator {
            $asked = new MessageBag(...array_values(array_filter(
                $messages->getMessages(),
                static fn (MessageInterface $message, int $index): bool => ($positions[$index] ?? -1) < $from,
                \ARRAY_FILTER_USE_BOTH,
            )));

            return $this->assistant->resumeLive(PausedAnswer::decode($paused, $messages, $asked, $purpose, $context), $decisions);
        }, $paused, $away);
        $this->noteDecisions($conversation, $paused, $decisions);

        return $answer;
    }

    /**
     * Chaque geste décidé garde dans le fil ce qu'il proposait et ce que la personne en a dit :
     * le fil le montre encore quand on le relit.
     *
     * @param array<string, mixed> $paused
     * @param array<string, bool>  $decisions
     */
    private function noteDecisions(Conversation $conversation, array $paused, array $decisions): void
    {
        $from = PausedAnswer::from($paused);
        $described = [];

        foreach (PausedAnswer::pending($paused) as $gesture) {
            $described[$gesture->id()] = $gesture->description;
        }

        $rows = [];

        foreach ($this->conversations->messages($conversation->id, $from) as $row) {
            $call = $row->content['call'] ?? null;
            $id = \is_array($call) && \is_string($call['id'] ?? null) ? $call['id'] : null;

            if (MessageRole::Tool === $row->role && null !== $id && isset($described[$id], $decisions[$id])) {
                $row = new ConversationMessage($row->id, $row->conversation, $row->position, $row->role, ['decided' => $decisions[$id], 'gesture' => $described[$id]] + $row->content, $row->createdAt);
            }

            $rows[] = $row;
        }

        $this->conversations->replaceFrom($conversation->id, $from, $rows);
    }

    /**
     * @param \Closure(MessageBag, CallContext, array<int, int>): \Generator<int, Step|Text|Checkpoint, mixed, Answer> $start
     * @param array<string, mixed>|null                                                                                $paused la réponse en attente que celle-ci reprend
     * @param bool                                                                                                     $away   la réponse se fait hors de la requête de la personne
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     */
    private function answering(Conversation $conversation, int $from, string $instructions, \Closure $start, ?array $paused = null, bool $away = false): \Generator
    {
        $history = $this->conversations->messages($conversation->id, null === $conversation->summaryThrough ? 0 : $conversation->summaryThrough + 1);
        [$history, $dropped] = HistoryBudget::within($history);
        $unseen = $this->unseenFiles($conversation, $history);

        $system = trim(implode("\n\n", array_filter([
            trim($instructions),
            $this->remembered($conversation),
            null === $conversation->summary ? '' : self::SUMMARY_HEADING."\n".$conversation->summary,
            $dropped ? self::FORGOTTEN : '',
            [] === $unseen ? '' : self::UNSEEN_FILES.' '.implode(', ', array_map(static fn (string $name): string => '« '.$name.' »', $unseen)).'.',
        ])));
        $open = fn (string $reference): ?ReferencedFile => $this->referenced?->open($reference, $conversation->account);
        $messages = array_map(static fn (ConversationMessage $message): MessageInterface => MessageCodec::decode($message->role, MessageRole::User === $message->role ? MessageCodec::withReferencesOpened($message->content, $open) : $message->content), $history);
        $positions = array_map(static fn (ConversationMessage $message): int => $message->position, $history);

        if ('' !== $system) {
            array_unshift($messages, Message::forSystem($system));
            array_unshift($positions, -1);
        }

        $context = new CallContext($conversation->account, $conversation->subject, null, $conversation->id, $conversation->pace, away: $away);
        $sent = $this->prepared($conversation, new MessageBag(...$messages));

        if ((null === $sent->getSystemMessage()) !== ('' === $system)) {
            // La consigne que la préparation ajoute ou retire décale la place des messages.
            '' === $system ? array_unshift($positions, -1) : array_shift($positions);
        }
        $decided = null === $paused;
        $written = '';
        $watched = null;

        try {
            $live = $start($sent, $context, $positions);

            foreach ($live as $event) {
                if ($event instanceof Checkpoint) {
                    $this->keep($conversation, $history, $event->messages, $from);
                    $decided = true;
                    $written = '';

                    continue;
                }

                if ($this->stopAsked($conversation, $event instanceof Step, $watched)) {
                    return $this->stopped($conversation, $from, $written, new MessageBag(...$messages), $context);
                }

                if ($event instanceof Step) {
                    $conversation = $conversation->doing($event->label, $this->clock->now());
                    $this->conversations->update($conversation);
                } elseif ($event instanceof Text) {
                    $written .= $event->text;
                }

                yield $event;
            }

            $answer = $live->getReturn();
            $this->keep($conversation, $history, $answer->messages, $from);
            $this->markRun($conversation, $from, $answer->run(), $answer->sources);
            $conversation = $conversation->paused(Ending::AwaitingApproval === $answer->ending ? PausedAnswer::encode($answer, $from) : null)->unread($this->clock->now());
        } catch (\Throwable $failure) {
            if (!$decided) {
                $conversation = $conversation->paused($paused);
            }

            throw $failure;
        } finally {
            $this->conversations->update($conversation->doing(null, null));
        }

        return $answer;
    }

    /**
     * Ce qui part au modèle, passé par la préparation de l'application : le même nombre de
     * messages, dans le même ordre, la consigne exceptée.
     */
    private function prepared(Conversation $conversation, MessageBag $messages): MessageBag
    {
        if (null === $this->preparation) {
            return $messages;
        }

        $prepared = $this->preparation->prepare($conversation, $messages);
        $count = static fn (MessageBag $bag): int => \count(array_filter($bag->getMessages(), static fn (MessageInterface $message): bool => !$message instanceof SystemMessage));

        if ($count($prepared) !== $count($messages)) {
            throw new \LogicException('La préparation de la conversation doit rendre autant de messages qu\'elle en reçoit, dans le même ordre.');
        }

        return $prepared;
    }

    /**
     * Les notes que la réponse relit, sous leur portée ; rien quand la mémoire est coupée.
     */
    private function remembered(Conversation $conversation): string
    {
        if (null === $this->memories || null === $this->features || !$this->features->enabled(Feature::Memory, $conversation->account)) {
            return '';
        }

        $lines = [];

        foreach ($this->memories->recall($conversation->account, $conversation->subject) as $memory) {
            $lines[$memory->scope->value][] = '- '.str_replace("\n", ' ', $memory->text);
        }

        if ([] === $lines) {
            return '';
        }

        $blocks = [self::MEMORY_HEADING];

        foreach ([MemoryScope::Person->value => 'Pour la personne :', MemoryScope::Subject->value => 'Pour le sujet de ce fil :'] as $scope => $title) {
            if (isset($lines[$scope])) {
                $blocks[] = $title."\n".implode("\n", $lines[$scope]);
            }
        }

        $blocks[] = self::MEMORY_CONTRARY;

        return implode("\n\n", $blocks);
    }

    /**
     * Le dernier message de la réponse garde le tour qui l'a faite : de quoi retrouver ses appels.
     */
    /**
     * @param list<WebSource> $sources les pages trouvées en cherchant, rangées sous la réponse
     */
    private function markRun(Conversation $conversation, int $from, string $run, array $sources = []): void
    {
        $kept = $this->conversations->messages($conversation->id, $from);
        $last = $kept[\count($kept) - 1] ?? null;

        if ('' === $run || null === $last || MessageRole::Assistant !== $last->role) {
            return;
        }

        $this->conversations->replaceFrom($conversation->id, $last->position, [new ConversationMessage($last->id, $last->conversation, $last->position, $last->role, ['run' => $run] + ([] === $sources ? [] : ['sources' => array_map(static fn (WebSource $source): array => $source->toArray(), $sources)]) + $last->content, $last->createdAt)]);
    }

    /**
     * La personne a-t-elle demandé l'arrêt ? Le fil se relit à chaque étape, et au plus deux fois
     * par seconde pendant que le texte arrive.
     *
     * @param-out float $watched
     */
    private function stopAsked(Conversation $conversation, bool $step, ?float &$watched): bool
    {
        $now = (float) $this->clock->now()->format('U.u');

        if (!$step && null !== $watched && $now - $watched < self::STOP_WATCH) {
            return false;
        }

        $watched = $now;

        return self::STOPPING === $this->conversations->find($conversation->id)?->doing;
    }

    /**
     * Clôt la réponse arrêtée : le texte déjà écrit reste, suivi de la phrase qui dit l'arrêt.
     */
    private function stopped(Conversation $conversation, int $from, string $written, MessageBag $asked, CallContext $context): Answer
    {
        $kept = $this->conversations->messages($conversation->id, $from, false);
        $position = [] === $kept ? $from : $kept[\count($kept) - 1]->position + 1;
        $text = trim(trim($written)."\n\n_".self::STOPPED.'_');
        $message = Message::ofAssistant($text);
        $row = $this->row($conversation, $position, $message);
        \assert(null !== $row);
        $this->conversations->replaceFrom($conversation->id, $position, [$row]);

        return new Answer(Ending::Stopped, new TextResult($text), new MessageBag($message), $asked, $this->purposeOf($conversation), $context);
    }

    /**
     * Garde ce que la réponse a ajouté au fil, à partir d'une place, à la suite de l'historique
     * qu'elle a reçu. Une réponse sans texte ni appel d'outil ne prend pas de place.
     *
     * @param list<ConversationMessage> $history
     */
    private function keep(Conversation $conversation, array $history, MessageBag $messages, int $from): void
    {
        $said = array_values(array_filter($messages->getMessages(), static fn (MessageInterface $message): bool => !$message instanceof SystemMessage));
        $last = [] === $history ? $from - 1 : $history[\count($history) - 1]->position;
        $rows = [];

        foreach ($said as $index => $message) {
            $known = $history[$index] ?? null;
            $position = null === $known ? $last + $index - \count($history) + 1 : $known->position;

            if ($position < $from) {
                continue;
            }

            $row = $this->row($conversation, $position, $message, $known);

            if (null !== $row) {
                $rows[] = $row;
            }
        }

        $this->conversations->replaceFrom($conversation->id, $from, $rows);
    }

    /**
     * @return \Generator<int, Step, mixed, Conversation>
     */
    private function recall(Conversation $conversation): \Generator
    {
        if (null === $this->summarizer) {
            return $conversation;
        }

        $history = $this->conversations->messages($conversation->id, null === $conversation->summaryThrough ? 0 : $conversation->summaryThrough + 1);
        $cut = HistoryBudget::toSummarize($history);

        if (0 === $cut) {
            return $conversation;
        }

        yield new Step(self::RECALLING);
        $this->conversations->update($conversation->doing(self::RECALLING, $this->clock->now()));

        $summary = $this->summarizer->summarize($conversation->summary, \array_slice($history, 0, $cut), new CallContext($conversation->account, $conversation->subject));

        $through = $history[$cut - 1] ?? null;

        if (null !== $summary && null !== $through) {
            $conversation = $conversation->summarized($summary, $through->position);
        }

        $this->conversations->update($conversation);

        return $conversation;
    }

    /**
     * Les gestes en attente sont refusés : leur réponse dit qu'ils n'ont pas été faits.
     */
    private function refuseWaiting(Conversation $conversation): Conversation
    {
        $paused = $conversation->paused ?? [];
        $from = PausedAnswer::from($paused);
        $waiting = array_map(static fn ($gesture): string => $gesture->id(), PausedAnswer::pending($paused));
        $rows = [];

        foreach ($this->conversations->messages($conversation->id, $from) as $row) {
            $call = $row->content['call'] ?? null;

            if (MessageRole::Tool === $row->role && \is_array($call) && \in_array($call['id'] ?? null, $waiting, true)) {
                $row = new ConversationMessage($row->id, $row->conversation, $row->position, $row->role, ['result' => Assistant::REFUSED] + $row->content, $row->createdAt);
            }

            $rows[] = $row;
        }

        $this->conversations->replaceFrom($conversation->id, $from, $rows);
        $this->noteDecisions($conversation, $paused, array_fill_keys($waiting, false));
        $refused = $conversation->paused(null);
        $this->conversations->update($refused);

        return $refused;
    }

    /**
     * Le nom des pièces jointes des messages que l'historique envoyé ne contient plus.
     *
     * @param list<ConversationMessage> $history
     *
     * @return list<string>
     */
    private function unseenFiles(Conversation $conversation, array $history): array
    {
        $first = [] === $history ? \PHP_INT_MAX : $history[0]->position;
        $names = [];

        foreach ($this->conversations->messages($conversation->id, 0, false) as $message) {
            if ($message->position >= $first) {
                break;
            }

            foreach (MessageCodec::attachments($message->role, $message->content) as $file) {
                $names[] = $file['name'];
            }
        }

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => '' !== $name)));
    }

    private function row(Conversation $conversation, int $position, MessageInterface $message, ?ConversationMessage $known = null): ?ConversationMessage
    {
        $encoded = MessageCodec::encode($message);

        if (null === $encoded) {
            return null;
        }

        return null === $known
            ? new ConversationMessage(Uuid::v7()->toRfc4122(), $conversation->id, $position, $encoded[0], $encoded[1], $this->clock->now())
            : new ConversationMessage($known->id, $conversation->id, $position, $encoded[0], $encoded[1], $known->createdAt);
    }

    private function current(Conversation $conversation): Conversation
    {
        return $this->conversations->find($conversation->id) ?? throw new \LogicException(\sprintf('Le fil « %s » n\'existe plus.', $conversation->id));
    }

    private function purposeOf(Conversation $conversation): Purpose
    {
        return ($this->purposes)::tryFrom($conversation->purpose) ?? throw new RetiredPurpose($conversation);
    }

    private function serve(Conversation $conversation, ?Purpose $purpose): Conversation
    {
        if (null === $purpose || (string) $purpose->value === $conversation->purpose) {
            return $conversation;
        }

        $conversation = $conversation->serving((string) $purpose->value);
        $this->conversations->update($conversation);

        return $conversation;
    }
}
