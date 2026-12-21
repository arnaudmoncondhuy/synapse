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
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\FactCertainty;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Memories;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\MessageQuery;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ReferencedFile;
use ArnaudMoncondhuy\Synapse\ReferencedFiles;
use ArnaudMoncondhuy\Synapse\Reliability;
use ArnaudMoncondhuy\Synapse\UncleanableImage;
use ArnaudMoncondhuy\Synapse\WebSource;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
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
 *
 * Une application qui écrit hors ligne choisit elle-même l'identifiant de ses fils et de ses
 * messages : envoyés deux fois, ils ne se gardent qu'une. Elle peut aussi écrire le message de la
 * personne sans lancer de réponse ({@see write()}), et demander la réponse ensuite
 * ({@see reply()}, {@see replyLater()}).
 *
 * Avec un répartiteur d'événements, l'application apprend ce qui change sous ce qu'elle a tiré des
 * fils : des messages effacés ({@see MessagesForgotten}), un fil mis à la corbeille, revenu ou
 * effacé ({@see ConversationTrashed}, {@see ConversationRestored}, {@see ConversationRemoved}), les
 * données d'un message changées ({@see MessageDataChanged}). Chaque événement part une fois le
 * changement fait.
 */
final readonly class Chat
{
    public const string RECALLING = 'Je relis le début de la conversation';

    public const string MEMORY_HEADING = 'Ce qui a été retenu, et que tu dois prendre pour acquis :';

    public const string MEMORY_CONTRARY = 'Si la personne dit maintenant le contraire d\'une note, c\'est elle qui a raison : dis-le, et propose de retenir la nouvelle version. Ne propose pas de retenir ce qui est déjà noté.';

    public const string MEMORY_NUANCE = 'Une note marquée « probablement », « peut-être » ou « à vérifier » n\'est pas sûre : ne la prends pas pour acquise, et vérifie-la quand elle compte.';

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

    /** Le nom du son gardé d'une réponse dite à voix haute. */
    public const string VOICE_NAME = 'voix.wav';

    public const string FORGOTTEN = 'Le début de cette conversation, trop long, ne t\'est plus montré. Si la personne y fait allusion, dis-lui que tu ne le vois plus et demande-lui de le redire.';

    /** Ce qu'une ligne garde quand la réponse la réécrit : le modèle ne le voit pas, et ne le rend donc pas. */
    private const array UNSEEN = ['data' => true, 'dictated' => true];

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
        private ?EventDispatcherInterface $events = null,
    ) {
    }

    /**
     * Si les réponses se font ailleurs que dans la requête : l'application a une file.
     */
    public function answersLater(): bool
    {
        return null !== $this->queue;
    }

    /**
     * Ouvre un fil neuf. Avec un identifiant choisi par l'application — un fil ouvert hors ligne —,
     * le fil qui le porte déjà est rendu tel quel : ouvrir deux fois ne fait pas deux fils.
     *
     * @param string|null $id un UUID ; nul, le paquet en choisit un
     *
     * @throws \InvalidArgumentException quand l'identifiant n'est pas un UUID, ou qu'il est celui d'un fil d'un autre compte ou d'un autre sujet
     */
    public function open(Purpose $purpose, ?string $account, ?string $subject = null, ?string $id = null): Conversation
    {
        return $this->opened($purpose, $account, $subject, '', $id);
    }

    /**
     * Le fil principal du compte, ouvert au premier appel : celui où va ce qui se dit sans nommer de
     * fil, et où l'application écrit ce qu'elle a préparé ({@see post()}). Il ne porte sur aucune
     * fiche. Un compte n'en a qu'un ; mis à la corbeille, il cesse de l'être, et le suivant s'ouvre
     * au besoin.
     */
    public function main(Purpose $purpose, ?string $account): Conversation
    {
        $main = $this->conversations->main($account);

        if (null !== $main) {
            return $main;
        }

        try {
            return $this->opened($purpose, $account, null, '', null, true);
        } catch (\Throwable $taken) {
            // Une autre requête l'a ouvert au même moment : c'est le sien qui compte.
            return $this->conversations->main($account) ?? throw $taken;
        }
    }

    /**
     * Le fil devient le fil principal de son compte, à la place de celui qui l'était.
     *
     * @throws \LogicException quand le fil porte sur une fiche ou qu'il est à la corbeille
     */
    public function makeMain(Conversation $conversation): Conversation
    {
        $conversation = $this->current($conversation);

        if (null !== $conversation->subject || null !== $conversation->trashedAt) {
            throw new \LogicException('Seul un fil hors de la corbeille, qui ne porte sur aucune fiche, peut être le fil principal.');
        }

        if ($conversation->main) {
            return $conversation;
        }

        $previous = $this->conversations->main($conversation->account);

        if (null !== $previous) {
            $this->conversations->update($previous->asMain(false));
        }

        $main = $conversation->asMain(true);
        $this->conversations->update($main);

        return $main;
    }

    private function opened(Purpose $purpose, ?string $account, ?string $subject, string $title, ?string $id, bool $main = false): Conversation
    {
        if (null !== $id) {
            $id = self::chosen($id);
            $known = $this->conversations->find($id);

            if (null !== $known) {
                return $known->account === $account && $known->subject === $subject ? $known : throw new \InvalidArgumentException(\sprintf('L\'identifiant « %s » est déjà celui d\'un autre fil.', $id));
            }
        }

        $now = $this->clock->now();
        $conversation = new Conversation($id ?? Uuid::v7()->toRfc4122(), $account, $subject, (string) $purpose->value, mb_substr($title, 0, Conversation::TITLE_LENGTH), $now, $now, main: $main && null === $subject);
        $this->conversations->add($conversation);

        return $conversation;
    }

    /**
     * L'identifiant qu'une application a choisi, sous sa forme écrite.
     *
     * @throws \InvalidArgumentException quand ce n'est pas un UUID
     */
    private static function chosen(string $id): string
    {
        return Uuid::isValid($id) ? Uuid::fromString($id)->toRfc4122() : throw new \InvalidArgumentException(\sprintf('« %s » n\'est pas un UUID : un identifiant choisi par l\'application en est un.', $id));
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

    /**
     * Les messages de tous les fils de ce compte qui répondent à la recherche, d'un seul appel, sans
     * le contenu de leurs pièces jointes. Seuls les fils du compte sont lus.
     *
     * @return list<ConversationMessage>
     */
    public function findMessages(?string $account, MessageQuery $query): array
    {
        return $this->conversations->findMessages($account, $query);
    }

    /**
     * Les fils de ce compte qui répondent à la recherche, sur toutes ses fiches à la fois. Seuls les
     * fils du compte sont lus.
     *
     * @return list<Conversation>
     */
    public function findConversations(?string $account, ConversationQuery $query): array
    {
        return $this->conversations->findConversations($account, $query);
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

    /**
     * Met le fil à la corbeille ; un fil qui y était déjà y reste, sans que l'application en soit
     * prévenue une seconde fois.
     */
    public function trash(Conversation $conversation): Conversation
    {
        $current = $this->current($conversation);
        $trashed = $current->trashed($this->clock->now());
        $this->conversations->update($trashed);

        if (null === $current->trashedAt) {
            $this->events?->dispatch(new ConversationTrashed($trashed));
        }

        return $trashed;
    }

    /**
     * Sort le fil de la corbeille ; un fil qui n'y était pas ne change pas.
     */
    public function restore(Conversation $conversation): Conversation
    {
        $current = $this->current($conversation);
        $restored = $current->trashed(null);
        $this->conversations->update($restored);

        if (null !== $current->trashedAt) {
            $this->events?->dispatch(new ConversationRestored($restored));
        }

        return $restored;
    }

    /**
     * Efface le fil pour de bon, avec ses messages et leurs pièces jointes.
     */
    public function remove(Conversation $conversation): void
    {
        $current = $this->conversations->find($conversation->id);
        $messages = null === $current ? [] : $this->conversations->messages($current->id, 0, false);
        $this->conversations->remove($conversation->id);

        if (null !== $current) {
            $this->events?->dispatch(new ConversationRemoved($current, $messages));
        }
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
     * s'était donnée a trouvé, ce que l'application a préparé sans le moteur —, et le marque comme
     * non lu. Le modèle relit son texte avec le fil ; les données jointes, non : elles sont à
     * l'application, qui les relit par {@see ConversationMessage::data()}.
     *
     * @param array<mixed> $data ce que l'application joint au message — un compte rendu, des gestes faits —, en JSON au plus {@see ConversationMessage::DATA_BYTES} octets
     * @param string|null  $id   l'identifiant du message, un UUID ; un message déjà posé sous lui ne se pose pas deux fois
     *
     * @throws \LogicException           quand le fil ne peut pas le recevoir ({@see canPost()}) : le message couperait une réponse
     * @throws \InvalidArgumentException quand les données ne s'écrivent pas en JSON ou pèsent trop, ou que l'identifiant est pris
     */
    public function post(Conversation $conversation, string $text, array $data = [], ?string $id = null): Conversation
    {
        $conversation = $this->current($conversation);

        if (null !== $id) {
            $id = self::chosen($id);
            $known = $this->conversations->message($id);

            if (null !== $known) {
                return $known->conversation === $conversation->id && $known->posted() ? $conversation : throw new \InvalidArgumentException(\sprintf('L\'identifiant « %s » est déjà celui d\'un autre message.', $id));
            }
        }

        if (!$this->canPost($conversation)) {
            throw new \LogicException('Ce fil a une réponse en cours ou en attente : un message de l\'assistant la couperait.');
        }

        self::weighed($data);

        $stored = $this->conversations->messages($conversation->id, 0, false);
        $position = [] === $stored ? 0 : $stored[\count($stored) - 1]->position + 1;
        $row = $this->row($conversation, $position, Message::ofAssistant($text), null, $id);

        if (null === $row) {
            return $conversation;
        }

        $row = $row->withContent(['posted' => true] + ([] === $data ? [] : ['data' => $data]) + $row->content);

        $this->conversations->replaceFrom($conversation->id, $position, [$row]);
        $now = $this->clock->now();
        $conversation = ('' === $conversation->title ? $conversation->titled(Title::from($text)) : $conversation)->activeAt($now)->unread($now);
        $this->conversations->update($conversation);

        return $conversation;
    }

    /**
     * Change les données que l'application a jointes à un message du fil, de quelque rôle qu'il
     * soit, réponse du moteur comprise. Le message garde sa place, sa date, son texte, ses parties,
     * ses pièces jointes et sa voix ; le modèle ne relit pas ces données. Seule cette ligne
     * s'écrit : une réponse qui se fait dans le fil n'en est pas gênée, et ne les efface pas.
     *
     * @param array<mixed> $data les données qui remplacent les siennes, en JSON au plus {@see ConversationMessage::DATA_BYTES} octets ; vides, il n'en a plus
     *
     * @return bool faux quand le fil n'a pas ce message
     *
     * @throws \InvalidArgumentException quand les données ne s'écrivent pas en JSON ou pèsent trop
     */
    public function changeData(Conversation $conversation, string $message, array $data): bool
    {
        self::weighed($data);
        $conversation = $this->current($conversation);
        $found = $this->message($conversation, $message);

        if (null === $found) {
            return false;
        }

        if ($found->data() === $data) {
            return true;
        }

        if (!$this->conversations->replaceData($found->id, $data)) {
            return false;
        }

        $this->events?->dispatch(new MessageDataChanged($conversation, $found->withData($data), $found->data()));

        return true;
    }

    /**
     * Les données jointes à un message s'écrivent en JSON, et pèsent au plus
     * {@see ConversationMessage::DATA_BYTES} octets.
     *
     * @param array<mixed> $data
     *
     * @throws \InvalidArgumentException
     */
    private static function weighed(array $data): void
    {
        try {
            $weight = \strlen(json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        } catch (\JsonException $unwritable) {
            throw new \InvalidArgumentException('Les données jointes à un message doivent s\'écrire en JSON.', 0, $unwritable);
        }

        if ($weight > ConversationMessage::DATA_BYTES) {
            throw new \InvalidArgumentException(\sprintf('Les données jointes à un message pèsent au plus %d octets en JSON.', ConversationMessage::DATA_BYTES));
        }
    }

    /**
     * Ouvre un fil neuf, déjà nommé ; avec un identifiant choisi, comme {@see open()}.
     *
     * @throws \InvalidArgumentException
     */
    public function openTitled(Purpose $purpose, ?string $account, ?string $subject, string $title, ?string $id = null): Conversation
    {
        return $this->opened($purpose, $account, $subject, $title, $id);
    }

    /**
     * Efface un message du fil. Celui de la personne s'efface seul, comme celui que l'application a
     * posé ; une réponse du moteur s'efface entière, avec les appels d'outils qui l'ont faite, pour
     * que le modèle ne relise jamais un appel sans sa réponse. Ses pièces jointes partent avec lui.
     * Les autres messages gardent leur place.
     *
     * @return bool faux quand le fil n'a pas ce message
     *
     * @throws \LogicException quand une réponse se fait dans le fil ou y attend un accord
     */
    public function forget(Conversation $conversation, string $message): bool
    {
        $conversation = $this->current($conversation);

        if (null !== $conversation->paused || $this->answeringNow($conversation)) {
            throw new \LogicException('Ce fil a une réponse en cours ou en attente : aucun message ne s\'y efface.');
        }

        $rows = $this->conversations->messages($conversation->id, 0, false);
        $found = null;

        foreach ($rows as $index => $row) {
            if ($row->id === $message) {
                $found = $index;
            }
        }

        if (null === $found) {
            return false;
        }

        $gone = [$found];
        $target = $rows[$found];

        if (MessageRole::User !== $target->role && !$target->posted()) {
            $inAnswer = static fn (ConversationMessage $row): bool => MessageRole::User !== $row->role && !$row->posted();

            for ($before = $found - 1; $before >= 0 && $inAnswer($rows[$before]); --$before) {
                $gone[] = $before;
            }

            for ($after = $found + 1; $after < \count($rows) && $inAnswer($rows[$after]); ++$after) {
                $gone[] = $after;
            }
        }

        sort($gone);
        $first = $rows[$gone[0]]->position;
        $kept = array_values(array_filter($rows, static fn (ConversationMessage $row, int $index): bool => $row->position >= $first && !\in_array($index, $gone, true), \ARRAY_FILTER_USE_BOTH));
        $this->conversations->replaceFrom($conversation->id, $first, $kept);
        $this->events?->dispatch(new MessagesForgotten($conversation, array_map(static fn (int $index): ConversationMessage => $rows[$index], $gone)));

        return true;
    }

    /**
     * Garde avec une réponse le son de la phrase qu'elle dit à voix haute : il se relit ensuite
     * comme une pièce jointe ({@see voice()}), sans refaire la voix.
     *
     * @param string $sound  les octets du son
     * @param string $format son type, par exemple « audio/wav »
     *
     * @return bool faux quand le fil n'a pas cette réponse, ou qu'une réponse s'y fait en ce moment
     */
    public function keepVoice(Conversation $conversation, string $message, string $sound, string $format = 'audio/wav'): bool
    {
        $conversation = $this->current($conversation);

        if ($this->answeringNow($conversation) || '' === $sound) {
            return false;
        }

        $rows = $this->conversations->messages($conversation->id, 0, false);

        foreach ($rows as $index => $row) {
            if ($row->id !== $message || MessageRole::Assistant !== $row->role) {
                continue;
            }

            $voiced = $row->withContent(['voice' => ['name' => self::VOICE_NAME, 'format' => $format, 'data' => base64_encode($sound)]] + $row->content);
            $this->conversations->replaceFrom($conversation->id, $row->position, [$voiced, ...\array_slice($rows, $index + 1)]);

            return true;
        }

        return false;
    }

    /**
     * Le son gardé de la phrase qu'une réponse dit à voix haute ; nul quand il n'a pas été gardé.
     */
    public function voice(Conversation $conversation, string $message): ?ConversationAttachment
    {
        return $this->conversations->attachment($conversation->id, $message, ConversationMessage::VOICE);
    }

    /**
     * Un message du fil, sans le contenu de ses pièces jointes ; nul quand le fil ne l'a pas.
     */
    public function message(Conversation $conversation, string $message): ?ConversationMessage
    {
        $found = $this->conversations->message($message);

        return null === $found || $found->conversation !== $conversation->id ? null : $found;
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
        $followed = $this->conversations->messages($conversation->id, $asked->position + 1, false);
        $this->conversations->replaceFrom($conversation->id, $asked->position + 1, []);
        $conversation = $conversation->activeAt($this->clock->now())->failing(null);
        $this->conversations->update($conversation);

        if ([] !== $followed) {
            $this->events?->dispatch(new MessagesForgotten($conversation, $followed));
        }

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
     * @param string|null       $id           l'identifiant du message, un UUID choisi par l'application — un message écrit hors ligne — : déjà gardé, il ne se garde pas deux fois, et la réponse déjà faite se redonne sans appeler le modèle
     * @param bool              $dictated     la personne a dicté ce message : il le garde ({@see ConversationMessage::dictated()})
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     *
     * @throws NoSettings
     * @throws UncleanableImage
     * @throws RetiredPurpose            quand le fil garde un usage que l'application ne déclare plus, et qu'elle ne lui en donne pas d'autre
     * @throws AnswerFailed              quand le message est déjà gardé et que sa réponse se fait en ce moment
     * @throws \InvalidArgumentException quand l'identifiant n'est pas un UUID, ou qu'il est celui d'un autre message
     */
    public function say(Conversation $conversation, string|UserMessage $said, string $instructions = '', array $capabilities = [], ?array $tools = null, ?Purpose $purpose = null, ?string $id = null, bool $dictated = false): \Generator
    {
        $asked = $this->knownAsked($conversation, $id);

        if (null !== $asked) {
            return yield from $this->again($this->serve($this->current($conversation), $purpose), $asked, $instructions, $capabilities, $tools);
        }

        [$conversation, $from] = $this->kept($conversation, $said, $purpose, $id, $dictated);

        return yield from $this->answerTo($conversation, $from, $instructions, $capabilities, $tools, false);
    }

    /**
     * Garde le message de la personne à la suite du fil, sans lancer de réponse : l'application la
     * demandera quand elle voudra ({@see reply()}, {@see replyLater()}), ou jamais. Un geste qui
     * attendait l'accord de la personne est refusé, comme quand elle parle.
     *
     * @param array<mixed> $data     ce que l'application joint au message, en JSON au plus {@see ConversationMessage::DATA_BYTES} octets ; le modèle ne le relit pas
     * @param bool         $dictated la personne a dicté ce message
     * @param string|null  $id       l'identifiant du message, un UUID choisi par l'application : déjà gardé dans ce fil, le message ne se garde pas deux fois et se rend tel qu'il est
     *
     * @return ConversationMessage le message gardé, sans le contenu de ses pièces jointes
     *
     * @throws AnswerFailed              quand une réponse se fait en ce moment dans ce fil
     * @throws \InvalidArgumentException quand les données ne s'écrivent pas en JSON ou pèsent trop, que l'identifiant n'est pas un UUID ou qu'il est celui d'un autre message
     * @throws UncleanableImage
     */
    public function write(Conversation $conversation, string|UserMessage $said, array $data = [], bool $dictated = false, ?string $id = null): ConversationMessage
    {
        $known = $this->knownAsked($conversation, $id);

        if (null !== $known) {
            return $known;
        }

        self::weighed($data);

        if ($this->answeringNow($this->current($conversation))) {
            throw new AnswerFailed(AnswerFailed::BUSY);
        }

        [, , $row] = $this->kept($conversation, $said, null, $id, $dictated, $data, false);

        return $this->conversations->message($row->id) ?? $row;
    }

    /**
     * Répond au dernier message de la personne, gardé sans réponse ({@see write()}). Une réponse
     * qui le suit déjà se redonne sans appeler le modèle, comme pour un message arrivé deux fois.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     *
     * @throws \LogicException quand le fil n'a pas de message de la personne
     * @throws AnswerFailed    quand la réponse manque et qu'une autre se fait en ce moment dans ce fil
     * @throws RetiredPurpose
     */
    public function reply(Conversation $conversation, string $instructions = '', array $capabilities = [], ?array $tools = null, ?Purpose $purpose = null): \Generator
    {
        $conversation = $this->serve($this->current($conversation), $purpose);
        $asked = $this->lastAsked($conversation) ?? throw new \LogicException('Ce fil n\'a aucun message de la personne à qui répondre.');

        return yield from $this->again($conversation, $asked, $instructions, $capabilities, $tools);
    }

    /**
     * Confie à la file la réponse au dernier message de la personne, gardé sans réponse
     * ({@see write()}). Une réponse qui le suit déjà, ou qui se fait, se suit sans être confiée
     * une seconde fois.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return AnswerRequest de quoi suivre la réponse ({@see follow()})
     *
     * @throws \LogicException quand l'application n'a pas de file, ou que le fil n'a pas de message de la personne
     */
    public function replyLater(Conversation $conversation, string $instructions = '', array $capabilities = [], ?array $tools = null, ?Purpose $purpose = null): AnswerRequest
    {
        $this->queueOrFail();
        $conversation = $this->serve($this->current($conversation), $purpose);
        $asked = $this->lastAsked($conversation) ?? throw new \LogicException('Ce fil n\'a aucun message de la personne à qui répondre.');

        return $this->handAgain($conversation, $asked, $instructions, $capabilities, $tools, $purpose);
    }

    /**
     * Le message de la personne que l'identifiant choisi désigne déjà dans ce fil ; nul quand il est
     * neuf.
     *
     * @throws \InvalidArgumentException quand l'identifiant n'est pas un UUID, ou qu'il est celui d'un autre message
     */
    private function knownAsked(Conversation $conversation, ?string $id): ?ConversationMessage
    {
        if (null === $id) {
            return null;
        }

        $known = $this->conversations->message(self::chosen($id));

        if (null === $known) {
            return null;
        }

        return $known->conversation === $conversation->id && MessageRole::User === $known->role ? $known : throw new \InvalidArgumentException(\sprintf('L\'identifiant « %s » est déjà celui d\'un autre message.', $known->id));
    }

    /**
     * Le message de la personne arrive une seconde fois : la réponse déjà écrite se redonne, et
     * celle qui manque se fait.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     */
    private function again(Conversation $conversation, ConversationMessage $asked, string $instructions, array $capabilities, ?array $tools): \Generator
    {
        $from = $asked->position + 1;

        if ([] !== $this->conversations->messages($conversation->id, $from, false)) {
            return yield from $this->written($conversation, $from);
        }

        if ($this->answeringNow($conversation)) {
            throw new AnswerFailed(AnswerFailed::BUSY);
        }

        $conversation = $conversation->failing(null);
        $this->conversations->update($conversation);

        return yield from $this->answerTo($conversation, $from, $instructions, $capabilities, $tools, false);
    }

    /**
     * Garde le message de la personne, et confie la réponse à la file de l'application : elle se
     * fera dans un autre processus, qui l'écrira dans le fil. Le fil dit qu'elle attend.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     * @param string|null       $id           l'identifiant du message, comme pour {@see say()} : déjà gardé, sa réponse faite ou en cours se suit sans être confiée une seconde fois
     * @param bool              $dictated     la personne a dicté ce message
     *
     * @return AnswerRequest ce qui a été confié, de quoi suivre la réponse ({@see follow()})
     *
     * @throws AnswerFailed              quand une réponse se fait déjà dans ce fil
     * @throws \LogicException           quand l'application n'a pas de file
     * @throws RetiredPurpose
     * @throws \InvalidArgumentException quand l'identifiant n'est pas un UUID, ou qu'il est celui d'un autre message
     */
    public function sayLater(Conversation $conversation, string|UserMessage $said, string $instructions = '', array $capabilities = [], ?array $tools = null, ?Purpose $purpose = null, ?string $id = null, bool $dictated = false): AnswerRequest
    {
        $this->queueOrFail();
        $asked = $this->knownAsked($conversation, $id);

        if (null !== $asked) {
            return $this->handAgain($this->serve($this->current($conversation), $purpose), $asked, $instructions, $capabilities, $tools, $purpose);
        }

        if ($this->answeringNow($this->current($conversation))) {
            throw new AnswerFailed(AnswerFailed::BUSY);
        }

        [$conversation, $from] = $this->kept($conversation, $said, $purpose, $id, $dictated);

        return $this->hand($conversation, new AnswerRequest($conversation->id, AnswerRequest::SAY, $from, $instructions, $capabilities, $tools, null === $purpose ? null : (string) $purpose->value));
    }

    /**
     * Confie à la file la réponse à un message déjà gardé : faite ou en train de se faire, elle se
     * suit sans être confiée une seconde fois.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     */
    private function handAgain(Conversation $conversation, ConversationMessage $asked, string $instructions, array $capabilities, ?array $tools, ?Purpose $purpose): AnswerRequest
    {
        $request = new AnswerRequest($conversation->id, AnswerRequest::SAY, $asked->position + 1, $instructions, $capabilities, $tools, null === $purpose ? null : (string) $purpose->value);

        if ([] !== $this->conversations->messages($conversation->id, $asked->position + 1, false) || $this->answeringNow($conversation)) {
            return $request;
        }

        return $this->hand($conversation->failing(null), $request);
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

        $paused = $conversation->paused;

        foreach ($this->conversations->messages($conversation->id, $from, false) as $row) {
            if (MessageRole::User === $row->role) {
                // La personne a parlé depuis : la réponse cherchée s'arrête là, et n'attend plus rien.
                $paused = null;

                break;
            }

            $last = $row;

            if (MessageRole::Tool === $row->role) {
                $call = $row->content['call'] ?? null;
                $made[] = \is_array($call) && \is_string($call['name'] ?? null) ? $call['name'] : '';

                continue;
            }

            $readable = MessageCodec::readable($row->role, $row->content);
            $text = '' === trim($readable) ? $text : $readable;
            $run = \is_string($row->content['run'] ?? null) ? $row->content['run'] : $run;
        }

        if (null === $paused && null !== $last && MessageRole::Tool === $last->role && \is_string($last->content['result'] ?? null)) {
            $text = $last->content['result'];
        }

        $ending = match (true) {
            null !== $paused => Ending::AwaitingApproval,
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
            null === $paused ? [] : PausedAnswer::pending($paused),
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
     * @param array<mixed> $data
     * @param bool         $answered une réponse le suivra : le fil doit savoir qui la fera
     *
     * @return array{Conversation, int, ConversationMessage} le fil, la place où sa réponse commencera, et le message gardé
     */
    private function kept(Conversation $conversation, string|UserMessage $said, ?Purpose $purpose, ?string $id = null, bool $dictated = false, array $data = [], bool $answered = true): array
    {
        $conversation = $this->serve($this->current($conversation), $purpose);

        if ($answered) {
            // Un fil qui ne sait plus qui répond ne garde pas le message qu'il ne pourra pas servir.
            $this->purposeOf($conversation);
        }

        if (null !== $conversation->paused) {
            $conversation = $this->refuseWaiting($conversation);
        }

        $stored = $this->conversations->messages($conversation->id, 0, false);
        $position = [] === $stored ? 0 : $stored[\count($stored) - 1]->position + 1;
        $message = $said instanceof UserMessage ? $said : Message::ofUser($said);
        $row = $this->row($conversation, $position, $message, null, null === $id ? null : self::chosen($id));
        \assert(null !== $row);
        $row = $row->withContent(($dictated ? ['dictated' => true] : []) + ([] === $data ? [] : ['data' => $data]) + $row->content);
        $this->conversations->replaceFrom($conversation->id, $position, [$row]);

        if ('' === $conversation->title) {
            $readable = MessageCodec::readable($row->role, $row->content);
            $conversation = $conversation->titled(Title::from('' === trim($readable) ? MessageCodec::heard($row->role, $row->content) : $readable));
        }

        $conversation = $conversation->activeAt($this->clock->now())->failing(null);
        $this->conversations->update($conversation);

        return [$conversation, $position + 1, $row];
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
        $nuanced = false;

        foreach ($this->memories->recall($conversation->account, $conversation->subject) as $memory) {
            $doubt = match ($memory->certainty) {
                FactCertainty::Sure => '',
                FactCertainty::Probable => 'Probablement : ',
                FactCertainty::Hypothesis => 'Peut-être : ',
            };
            $check = Reliability::Others === $memory->reliability ? ' (à vérifier)' : '';
            $nuanced = $nuanced || '' !== $doubt || '' !== $check;
            $lines[$memory->scope->value][] = '- '.$doubt.str_replace("\n", ' ', $memory->text).$check;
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

        if ($nuanced) {
            $blocks[] = self::MEMORY_NUANCE;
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

    /**
     * La ligne d'un message du fil. Une ligne déjà gardée garde son identifiant, sa date, et ce que
     * le modèle ne voit pas : les données de l'application, et si la personne l'a dicté.
     */
    private function row(Conversation $conversation, int $position, MessageInterface $message, ?ConversationMessage $known = null, ?string $id = null): ?ConversationMessage
    {
        $encoded = MessageCodec::encode($message);

        if (null === $encoded) {
            return null;
        }

        return null === $known
            ? new ConversationMessage($id ?? Uuid::v7()->toRfc4122(), $conversation->id, $position, $encoded[0], $encoded[1], $this->clock->now())
            : new ConversationMessage($known->id, $conversation->id, $position, $encoded[0], array_intersect_key($known->content, self::UNSEEN) + $encoded[1], $known->createdAt);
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
