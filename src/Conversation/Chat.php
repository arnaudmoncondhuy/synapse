<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\Checkpoint;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\Step;
use ArnaudMoncondhuy\Synapse\Agent\Text;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\UncleanableImage;
use Psr\Clock\ClockInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\UserMessage;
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
 */
final readonly class Chat
{
    public const string RECALLING = 'Je relis le début de la conversation';

    public const string SUMMARY_HEADING = 'Résumé du début de la conversation, que tu ne vois plus :';

    public const string UNSEEN_FILES = 'Pièces jointes du début de la conversation, que tu ne vois plus et que l\'outil read_attachment peut te remettre si la question en a besoin :';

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
    ) {
    }

    public function open(Purpose $purpose, ?string $account, ?string $subject = null): Conversation
    {
        $now = $this->clock->now();
        $conversation = new Conversation(Uuid::v7()->toRfc4122(), $account, $subject, (string) $purpose->value, '', $now, $now);
        $this->conversations->add($conversation);

        return $conversation;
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
     * mots, tous, le plus récemment actif d'abord.
     *
     * @return list<Conversation>
     */
    public function search(?string $account, ?string $subject, string $words, int $limit = 50, int $offset = 0): array
    {
        return $this->conversations->search($account, $subject, $words, $limit, $offset);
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

        $conversation = $conversation->activeAt($this->clock->now());
        $this->conversations->update($conversation);
        $conversation = yield from $this->recall($conversation);
        $purpose = $this->purposeOf($conversation);

        $assistant = $this->assistant;
        $start = static function (MessageBag $messages, CallContext $context) use ($assistant, $purpose, $capabilities, $tools): \Generator {
            return $assistant->answerLive($purpose, $messages, $context, $capabilities, $tools);
        };

        return yield from $this->answering($conversation, $position + 1, $instructions, $start);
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
        $conversation = $this->serve($this->current($conversation), $purpose);
        $paused = $conversation->paused ?? throw new \LogicException('Ce fil n\'attend l\'accord de personne.');
        $from = PausedAnswer::from($paused);
        $purpose = $this->purposeOf($conversation);
        $conversation = $conversation->activeAt($this->clock->now());

        // Le fil n'attend plus d'accord dès que la décision est prise : un second clic n'y trouve
        // plus rien à accepter. Si la reprise échoue avant d'avoir fait les gestes, l'attente revient.
        $this->conversations->update($conversation->paused(null));

        return yield from $this->answering($conversation->paused(null), $from, $instructions, function (MessageBag $messages, CallContext $context, array $positions) use ($paused, $from, $purpose, $decisions): \Generator {
            $asked = new MessageBag(...array_values(array_filter(
                $messages->getMessages(),
                static fn (MessageInterface $message, int $index): bool => ($positions[$index] ?? -1) < $from,
                \ARRAY_FILTER_USE_BOTH,
            )));

            return $this->assistant->resumeLive(PausedAnswer::decode($paused, $messages, $asked, $purpose, $context), $decisions);
        }, $paused);
    }

    /**
     * @param \Closure(MessageBag, CallContext, array<int, int>): \Generator<int, Step|Text|Checkpoint, mixed, Answer> $start
     * @param array<string, mixed>|null                                                                                $paused la réponse en attente que celle-ci reprend
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     */
    private function answering(Conversation $conversation, int $from, string $instructions, \Closure $start, ?array $paused = null): \Generator
    {
        $history = $this->conversations->messages($conversation->id, null === $conversation->summaryThrough ? 0 : $conversation->summaryThrough + 1);
        [$history, $dropped] = HistoryBudget::within($history);
        $unseen = $this->unseenFiles($conversation, $history);

        $system = trim(implode("\n\n", array_filter([
            trim($instructions),
            null === $conversation->summary ? '' : self::SUMMARY_HEADING."\n".$conversation->summary,
            $dropped ? self::FORGOTTEN : '',
            [] === $unseen ? '' : self::UNSEEN_FILES.' '.implode(', ', array_map(static fn (string $name): string => '« '.$name.' »', $unseen)).'.',
        ])));
        $messages = array_map(static fn (ConversationMessage $message): MessageInterface => MessageCodec::decode($message->role, $message->content), $history);
        $positions = array_map(static fn (ConversationMessage $message): int => $message->position, $history);

        if ('' !== $system) {
            array_unshift($messages, Message::forSystem($system));
            array_unshift($positions, -1);
        }

        $context = new CallContext($conversation->account, $conversation->subject, null, $conversation->id);
        $decided = null === $paused;

        try {
            $live = $start(new MessageBag(...$messages), $context, $positions);

            foreach ($live as $event) {
                if ($event instanceof Checkpoint) {
                    $this->keep($conversation, $history, $event->messages, $from);
                    $decided = true;

                    continue;
                }

                if ($event instanceof Step) {
                    $conversation = $conversation->doing($event->label, $this->clock->now());
                    $this->conversations->update($conversation);
                }

                yield $event;
            }

            $answer = $live->getReturn();
            $this->keep($conversation, $history, $answer->messages, $from);
            $conversation = $conversation->paused(Ending::AwaitingApproval === $answer->ending ? PausedAnswer::encode($answer, $from) : null);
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
