<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\CodeSandbox;
use ArnaudMoncondhuy\Synapse\Agent\PersonQuestion;
use ArnaudMoncondhuy\Synapse\Agent\Speaker;
use ArnaudMoncondhuy\Synapse\Agent\ToolFailure;
use ArnaudMoncondhuy\Synapse\Agent\WebBrowser;
use ArnaudMoncondhuy\Synapse\ChatOpenings;
use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversation\ChatFiles;
use ArnaudMoncondhuy\Synapse\Conversation\CitedFile;
use ArnaudMoncondhuy\Synapse\Conversation\MessageCodec;
use ArnaudMoncondhuy\Synapse\Conversation\PausedAnswer;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\DataZone;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\FileReference;
use ArnaudMoncondhuy\Synapse\KeptImage;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\Pace;
use ArnaudMoncondhuy\Synapse\ReferencedFiles;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\ThreadState;
use ArnaudMoncondhuy\Synapse\WebSource;

/**
 * Ce que la page montre d'une discussion, pour la personne qui la regarde.
 *
 * Un fil qui n'est pas à elle, ou pas sur ce sujet, n'existe pas pour elle : il n'est ni montré
 * ni distingué d'un fil inconnu.
 */
final readonly class ChatScreen
{
    /** Les fils montrés à côté de la discussion ; les suivants sont sur la page de tous les fils. */
    public const int LISTED = 10;

    /** Les fils d'une page de la liste de tous les fils. */
    public const int PER_PAGE = 50;

    /** Les fils lus à la fois quand ceux dont le sujet est fermé s'écartent. */
    private const int READ_AT_ONCE = 200;

    /** Les messages lus en plus de ceux demandés, pour les outils qu'un tour a appelés. */
    private const int READ_WITH_LAST = 20;

    public function __construct(
        private Chat $chat,
        private ChatSetup $setup,
        private Markdown $markdown,
        private ?ChatOpenings $openings = null,
        private ?Features $features = null,
        private ?SettingsStore $settings = null,
        private ?Speaker $speaker = null,
        private ?ReferencedFiles $referenced = null,
        private ChatFiles $files = new ChatFiles(),
    ) {
    }

    /**
     * @param string|null $conversation le fil à montrer ; nul pour le plus récent du sujet
     * @param bool        $fresh        une discussion pas encore commencée, quel que soit le fil le plus récent
     *
     * @return ChatView|null nul quand la personne ne peut pas parler de ce sujet
     */
    public function view(?string $subject, ?string $conversation = null, bool $fresh = false): ?ChatView
    {
        if (!$this->setup->allows($subject)) {
            return null;
        }

        $conversations = $this->chat->latest($this->setup->account(), $subject, self::LISTED + 1);
        $more = \count($conversations) > self::LISTED;
        $conversations = \array_slice($conversations, 0, self::LISTED);
        $shown = match (true) {
            $fresh => null,
            null !== $conversation => $this->find($conversation, $subject),
            default => $conversations[0] ?? null,
        };

        return new ChatView(
            $subject,
            $shown,
            $conversations,
            null === $shown ? [] : $this->bubbles($shown),
            null === $shown || null === $shown->paused ? [] : PausedAnswer::pending($shown->paused),
            $more,
            null !== $shown && $this->chat->answeringNow($shown),
            null !== $shown && $this->retriable($shown),
            null === $shown && $this->offersOpenings() ? $this->openings?->openings($subject) ?? [] : [],
            $this->chat->now(),
            null === $shown ? $this->openings?->abilities($subject) ?? [] : [],
            $this->paceChoices($subject, null === $shown ? $this->lastPace($conversations) : $shown->pace),
            null !== $this->speaker && false !== $this->features?->enabled(Feature::Voice, $this->setup->account()),
            null !== $this->speaker && false !== $this->features?->enabled(Feature::VoiceConversation, $this->setup->account()),
            array_map(fn (FileReference $file): array => ['reference' => $file->reference, 'name' => $file->name, 'format' => $file->format, 'url' => $this->referenced?->url($file->reference)], $this->offeredFiles($subject)),
            $this->files->accepted(),
            $this->chat->acceptsWhileAnswering(),
        );
    }

    /**
     * Les fichiers cités par un message, s'ils sont tous proposés à la personne dans ce fil ; nul
     * dès que l'un ne l'est pas.
     *
     * @param list<string> $references
     *
     * @return list<CitedFile>|null
     */
    public function cited(array $references, ?string $subject): ?array
    {
        if ([] === $references) {
            return [];
        }

        $offered = [];

        foreach ($this->offeredFiles($subject) as $file) {
            $offered[$file->reference] = $file;
        }

        $cited = [];

        foreach (array_unique($references) as $reference) {
            if (!isset($offered[$reference])) {
                return null;
            }

            $cited[] = new CitedFile($offered[$reference]);
        }

        return $cited;
    }

    /**
     * @return list<FileReference>
     */
    private function offeredFiles(?string $subject): array
    {
        return $this->referenced?->offered($this->setup->account(), $subject) ?? [];
    }

    /**
     * L'allure qu'un formulaire envoie, si les réglages la déclarent ; sinon nulle.
     */
    public function declaredPace(string $posted): ?string
    {
        $settings = $this->settings?->current()?->settings();

        return null === $settings || \count($settings->paces()) < 2 ? null : $settings->pace($posted)?->key;
    }

    /**
     * L'allure du dernier fil de la personne ici : un fil neuf la reprend.
     *
     * @param list<Conversation> $conversations
     */
    private function lastPace(array $conversations): ?string
    {
        foreach ($conversations as $conversation) {
            if (null !== $conversation->pace) {
                return $conversation->pace;
            }
        }

        return null;
    }

    /**
     * @return list<PaceChoice>
     */
    private function paceChoices(?string $subject, ?string $current): array
    {
        $settings = $this->settings?->current()?->settings();
        $paces = $settings?->paces() ?? [];

        if (null === $settings || \count($paces) < 2) {
            return [];
        }

        $chosen = null !== $current && null !== $settings->pace($current) ? $current : $paces[0]->key;
        $purpose = $this->setup->purpose($subject);
        $now = $this->chat->now();

        return array_map(static fn (Pace $pace): PaceChoice => new PaceChoice(
            $pace->key,
            $pace->label,
            $pace->key === $chosen,
            DataZone::inEurope(($settings->routesFor($purpose, $now, $pace->key)[0] ?? null)?->region),
        ), $paces);
    }

    private function offersOpenings(): bool
    {
        return $this->features?->enabled(Feature::Openings, $this->setup->account()) ?? true;
    }

    /**
     * Une page de tous les fils de la personne sur ce sujet, ceux qui contiennent ces mots si elle
     * en a donné ; ceux de sa corbeille, si elle la regarde.
     *
     * @return array{conversations: list<Conversation>, more: bool}|null nul quand la personne ne
     *                                                                   peut pas parler de ce sujet
     */
    public function threads(?string $subject, string $words, int $page, bool $trashed = false): ?array
    {
        if (!$this->setup->allows($subject)) {
            return null;
        }

        $found = $this->chat->search($this->setup->account(), $subject, $words, self::PER_PAGE + 1, (max(1, $page) - 1) * self::PER_PAGE, $trashed);

        return ['conversations' => \array_slice($found, 0, self::PER_PAGE), 'more' => \count($found) > self::PER_PAGE];
    }

    /**
     * Une page de tous les fils de la personne, quel que soit leur sujet, sauf ceux dont elle ne peut
     * plus parler.
     *
     * @return array{conversations: list<Conversation>, more: bool}
     */
    public function allThreads(string $words, int $page, bool $trashed = false): array
    {
        $allowed = [];
        $shown = [];
        $passed = (max(1, $page) - 1) * self::PER_PAGE;
        $offset = 0;

        do {
            $read = $this->chat->findConversations($this->setup->account(), new ConversationQuery($trashed ? ThreadState::Trashed : ThreadState::Kept, limit: self::READ_AT_ONCE, words: $words, offset: $offset));
            $offset += self::READ_AT_ONCE;

            foreach ($read as $conversation) {
                $key = null === $conversation->subject ? '' : 's:'.$conversation->subject;

                if ($allowed[$key] ??= $this->setup->allows($conversation->subject)) {
                    $shown[] = $conversation;
                }
            }
        } while (self::READ_AT_ONCE === \count($read) && \count($shown) <= $passed + self::PER_PAGE);

        return ['conversations' => \array_slice($shown, $passed, self::PER_PAGE), 'more' => \count($shown) > $passed + self::PER_PAGE];
    }

    /**
     * Met à la corbeille ceux de ces fils qui sont à la personne ; les autres sont ignorés.
     *
     * @param list<string> $ids
     *
     * @return int le nombre de fils mis à la corbeille
     */
    public function trashMany(array $ids): int
    {
        $trashed = 0;

        foreach (array_unique($ids) as $id) {
            $conversation = $this->owned($id);

            if (null !== $conversation && null === $conversation->trashedAt) {
                $this->chat->trash($conversation);
                ++$trashed;
            }
        }

        return $trashed;
    }

    /**
     * Le dernier message du fil est celui de la personne, et aucune réponse ne se fait ni n'attend :
     * la réponse a manqué, elle peut se refaire.
     */
    public function retriable(Conversation $conversation): bool
    {
        if (null !== $conversation->paused || $this->chat->answeringNow($conversation)) {
            return false;
        }

        $last = $this->chat->lastMessages($conversation, 1)[0] ?? null;

        return null !== $last && MessageRole::User === $last->role && !$last->unreadable();
    }

    /**
     * Sort de la corbeille ceux de ces fils qui sont à la personne ; les autres sont ignorés.
     *
     * @param list<string> $ids
     *
     * @return int le nombre de fils restaurés
     */
    public function restoreMany(array $ids): int
    {
        $restored = 0;

        foreach (array_unique($ids) as $id) {
            $conversation = $this->owned($id);

            if (null !== $conversation && null !== $conversation->trashedAt) {
                $this->chat->restore($conversation);
                ++$restored;
            }
        }

        return $restored;
    }

    /**
     * Le fil, s'il est à la personne, sur ce sujet, et hors de la corbeille.
     */
    public function find(string $id, ?string $subject): ?Conversation
    {
        $conversation = $this->chat->find($id, $this->setup->account());

        return null === $conversation || null !== $conversation->trashedAt || $conversation->subject !== $subject || !$this->setup->allows($conversation->subject) ? null : $conversation;
    }

    /**
     * Le fil, s'il est à la personne et qu'elle peut toujours parler de son sujet.
     */
    public function owned(string $id): ?Conversation
    {
        $conversation = $this->chat->find($id, $this->setup->account());

        return null === $conversation || !$this->setup->allows($conversation->subject) ? null : $conversation;
    }

    /**
     * Une pièce jointe d'un fil de la personne, hors de la corbeille.
     */
    public function attachment(string $conversation, string $message, int $place): ?ConversationAttachment
    {
        $owned = $this->owned($conversation);

        return null === $owned || null !== $owned->trashedAt ? null : $this->chat->attachment($owned, $message, $place);
    }

    /**
     * La réponse mise en forme, telle que la page la montre une fois arrivée.
     */
    public function answerHtml(string $text): string
    {
        return $this->markdown->html($text);
    }

    /**
     * @param list<ConversationMessage>|null $messages les messages à dessiner ; nul, tout le fil
     * @param bool                           $html     faux, `html` reste vide : la mise en forme ne se calcule pas
     *
     * @return list<Bubble>
     */
    private function bubbles(Conversation $conversation, ?array $messages = null, bool $html = true): array
    {
        $bubbles = [];
        $trace = [];
        $choices = [];
        $drawn = [];

        foreach ($messages ?? $this->chat->messages($conversation, false) as $message) {
            if (MessageRole::Tool === $message->role && $message->unreadable()) {
                continue;
            }

            if (MessageRole::Tool === $message->role) {
                $call = \is_array($message->content['call'] ?? null) ? $message->content['call'] : [];

                if (\is_bool($message->content['decided'] ?? null)) {
                    $bubbles[] = new Bubble(Bubble::GESTURE, \is_string($message->content['gesture'] ?? null) ? $message->content['gesture'] : '', [], $message->createdAt, decided: $message->content['decided'], text: \is_string($message->content['gesture'] ?? null) ? $message->content['gesture'] : '', id: $message->id);
                } elseif (PersonQuestion::TOOL === ($call['name'] ?? null)) {
                    // La question se lit dans la réponse qui suit ; ses choix l'accompagnent.
                    $arguments = \is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
                    $choices = PersonQuestion::choicesOf($arguments['choices'] ?? null);

                    continue;
                }

                $files = array_map(static fn (array $file): BubbleFile => new BubbleFile($file['name'], $conversation->id, $message->id, $file['place'], str_starts_with($file['format'], 'image/') && ChatFiles::known($file['format']), made: true, format: $file['format']), MessageCodec::attachments($message->role, $message->content));
                $line = $this->traceLine($message->content, $files[0] ?? null);
                $trace[] = $line;
                $address = KeptImage::TOOL === ($call['name'] ?? null) && \is_string($message->content['result'] ?? null) ? KeptImage::addressIn($message->content['result']) : null;

                if (null !== $address) {
                    $drawn[] = new BubbleFile(KeptImage::MENTION, $conversation->id, $message->id, \count($drawn), true, true, $address, true);
                }

                // L'image d'une page lue se montre avec ses étapes.
                if (null === $line->page) {
                    $drawn = [...$drawn, ...$files];
                }

                continue;
            }

            if (MessageRole::User === $message->role) {
                $trace = [];
                $choices = [];
                $drawn = [];
            }

            $text = MessageCodec::readable($message->role, $message->content);
            $files = array_map(fn (array $file): BubbleFile => new BubbleFile($file['name'], $conversation->id, $message->id, $file['place'], str_starts_with($file['format'], 'image/'), null !== $file['reference'], null === $file['reference'] ? null : $this->referenced?->url($file['reference']), format: $file['format'], read: $file['read']), MessageCodec::attachments($message->role, $message->content));

            if (MessageRole::User !== $message->role) {
                $files = [...$files, ...$drawn];
            }

            if ('' === trim($text) && [] === $files) {
                continue;
            }

            $bubbles[] = MessageRole::User === $message->role
                ? new Bubble(Bubble::MINE, $html ? htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE) : '', $files, $message->createdAt, text: $text, id: $message->id, data: $message->data(), dictated: $message->dictated())
                : new Bubble(Bubble::THEIRS, $html ? $this->markdown->html($text) : '', $files, $message->createdAt, $trace, $choices, run: \is_string($message->content['run'] ?? null) ? $message->content['run'] : null, text: $text, sources: array_values(array_filter(array_map(WebSource::fromArray(...), \is_array($message->content['sources'] ?? null) ? $message->content['sources'] : []))), id: $message->id, spoken: $message->spoken(), posted: $message->posted(), data: $message->data(), voiced: null !== $message->voice());
            $trace = [];
            $choices = [];
            $drawn = [];
        }

        // Seule la dernière question attend encore sa réponse : les choix des autres sont passés.
        foreach ($bubbles as $index => $bubble) {
            if ([] !== $bubble->choices && $index !== \count($bubbles) - 1) {
                $bubbles[$index] = new Bubble($bubble->role, $bubble->html, $bubble->files, $bubble->at, $bubble->trace, run: $bubble->run, text: $bubble->text, sources: $bubble->sources, id: $bubble->id, spoken: $bubble->spoken, posted: $bubble->posted, data: $bubble->data, dictated: $bubble->dictated, voiced: $bubble->voiced);
            }
        }

        return $bubbles;
    }

    /**
     * Les bulles d'un fil, telles que les lit une application qui les dessine elle-même.
     *
     * @param bool $html faux, `html` reste vide : la mise en forme ne se calcule pas
     *
     * @return list<Bubble>
     */
    public function bubblesOf(Conversation $conversation, bool $html = true): array
    {
        return $this->bubbles($conversation, html: $html);
    }

    /**
     * Les dernières bulles d'un fil, sans leur `html`, et s'il y en a d'autres avant elles. Seule la
     * fin du fil se lit, et chaque bulle est celle que donnerait le fil entier.
     *
     * @param int<1, max> $last
     *
     * @return array{bubbles: list<Bubble>, earlier: bool}
     */
    public function lastBubbles(Conversation $conversation, int $last): array
    {
        $read = 2 * $last + self::READ_WITH_LAST;

        // Un tour aux nombreux outils peut remplir ce qui est lu à lui seul : on relit alors plus loin.
        do {
            $messages = $this->chat->lastMessages($conversation, $read);
            $whole = \count($messages) < $read;
            $bubbles = $this->bubbles($conversation, $whole ? $messages : self::fromWholeTurn($messages), false);
            $read *= 4;
        } while (!$whole && \count($bubbles) <= $last);

        return ['bubbles' => \array_slice($bubbles, -$last), 'earlier' => \count($bubbles) > $last];
    }

    /**
     * Ces messages, à partir du premier dont la bulle ne doit rien à ceux d'avant : une question de
     * la personne, ou ce qui suit une réponse écrite. Les outils, les choix et les images qui
     * précèdent une réponse lui restent ainsi attachés.
     *
     * @param list<ConversationMessage> $messages
     *
     * @return list<ConversationMessage>
     */
    private static function fromWholeTurn(array $messages): array
    {
        foreach ($messages as $index => $message) {
            if (MessageRole::User === $message->role) {
                return \array_slice($messages, $index);
            }

            if (MessageRole::Assistant === $message->role && '' !== trim(MessageCodec::readable($message->role, $message->content))) {
                return \array_slice($messages, $index + 1);
            }
        }

        return [];
    }

    /**
     * La dernière réponse du fil, pour l'événement qui la clôt en direct.
     *
     * @param string|null $message la réponse à rendre, quand la personne a pu écrire depuis ; nul, la dernière
     */
    public function lastAnswer(Conversation $conversation, ?string $message = null): ?Bubble
    {
        $bubbles = self::through($this->bubbles($conversation), $message);
        $last = $bubbles[\count($bubbles) - 1] ?? null;

        return null === $last || Bubble::THEIRS !== $last->role ? null : $last;
    }

    /**
     * Les réponses que le dernier tour a écrites avant sa dernière — un texte avant une question,
     * par exemple —, pour que l'événement qui le clôt en direct ne les perde pas.
     *
     * @return list<Bubble>
     */
    public function earlierAnswers(Conversation $conversation, ?string $message = null): array
    {
        $earlier = [];

        foreach (self::through($this->bubbles($conversation), $message) as $bubble) {
            $earlier = Bubble::THEIRS === $bubble->role ? [...$earlier, $bubble] : [];
        }

        return \array_slice($earlier, 0, -1);
    }

    /**
     * Les bulles du fil jusqu'à celle de ce message, comprise ; toutes, s'il n'en a pas.
     *
     * @param list<Bubble> $bubbles
     *
     * @return list<Bubble>
     */
    private static function through(array $bubbles, ?string $message): array
    {
        foreach ($bubbles as $index => $bubble) {
            if (null !== $message && $bubble->id === $message) {
                return \array_slice($bubbles, 0, $index + 1);
            }
        }

        return $bubbles;
    }

    /**
     * Les outils appelés pour la dernière réponse du fil, pour le bilan qui la suit.
     *
     * @return list<TraceLine>
     */
    public function lastTrace(Conversation $conversation): array
    {
        return $this->lastAnswer($conversation)->trace ?? [];
    }

    /**
     * @param array<string, mixed> $content
     */
    private function traceLine(array $content, ?BubbleFile $image): TraceLine
    {
        $call = $content['call'] ?? [];
        $name = \is_array($call) && \is_string($call['name'] ?? null) ? $call['name'] : '';
        $result = \is_string($content['result'] ?? null) ? $content['result'] : '';
        $state = match (true) {
            Assistant::REFUSED === $result => TraceLine::REFUSED,
            ToolFailure::told($result) => TraceLine::FAILED,
            default => TraceLine::DONE,
        };

        if (\is_array($content[ConversationMessage::PAGE] ?? null)) {
            return new TraceLine(WebBrowser::STEP, $state, page: ShownPage::kept($content[ConversationMessage::PAGE], $image));
        }

        if (CodeSandbox::TOOL !== $name) {
            return new TraceLine($this->chat->stepOf($name), $state);
        }

        $arguments = \is_array($call['arguments'] ?? null) ? $call['arguments'] : [];

        return new TraceLine(CodeSandbox::STEP, $state, \is_string($arguments['code'] ?? null) ? $arguments['code'] : '', Fence::opened($result));
    }
}
