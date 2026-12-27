<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\Agent\Speaker;
use ArnaudMoncondhuy\Synapse\AnswerRequest;
use ArnaudMoncondhuy\Synapse\Bridge\Http\LiveAnswer;
use ArnaudMoncondhuy\Synapse\Bridge\Http\Pulse;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\AnswerFailed;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversation\ChatFiles;
use ArnaudMoncondhuy\Synapse\Conversation\PausedAnswer;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\SearchClosed;
use ArnaudMoncondhuy\Synapse\ShownData;
use ArnaudMoncondhuy\Synapse\VoiceLine;
use ArnaudMoncondhuy\Synapse\WebSource;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Message;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * L'assistant pour une application qui dessine elle-même ses écrans — celle d'un téléphone : des
 * réponses en JSON, et chaque réponse de l'assistant en lignes JSON qui arrivent à mesure.
 *
 * Chaque requête dit la révision du contrat qu'elle parle, dans l'en-tête {@see HEADER} ; en
 * dessous de {@see MINIMUM}, elle reçoit un 426 et l'application se met à jour. Cet en-tête est
 * aussi ce qui garde une page d'un autre site d'écrire ici : un formulaire ne sait pas l'envoyer.
 *
 * Qui parle, et de quoi il peut parler, c'est la sécurité de l'application et sa {@see ChatSetup}
 * qui le disent, comme pour la fenêtre de discussion.
 */
final readonly class ApiController
{
    public const string HEADER = 'Synapse-Contract';

    public const int REVISION = 1;

    public const int MINIMUM = 1;

    public const string NO_CONTRACT = 'Chaque requête dit la révision du contrat qu\'elle parle, dans l\'en-tête Synapse-Contract.';

    public const string OUTDATED = 'Cette application est trop ancienne pour l\'assistant : mettez-la à jour.';

    public const string BUSY_THREAD = 'Une réponse se fait ou attend votre accord dans cette conversation : aucun message ne s\'y efface pour l\'instant.';

    public const string NOT_TRASHED = 'Seule une conversation à la corbeille s\'efface pour de bon : mettez-la d\'abord à la corbeille.';

    public const string NOT_AN_ID = 'L\'identifiant d\'un message ou d\'une conversation choisi par l\'application est un UUID.';

    /** Le plus de messages que `last` peut demander. */
    public const int MOST_MESSAGES = 500;

    public const string NOT_A_LAST = 'Le nombre de derniers messages demandé (last) est un entier de 1 à 500.';

    public const string NOT_JSON = 'Le corps de la requête n\'est pas un objet JSON.';

    /**
     * @param bool $speaks faux, l'API ne fait jamais parler la voix : elle ne rend que les sons déjà gardés
     */
    public function __construct(
        private Chat $chat,
        private ChatScreen $screen,
        private ChatSetup $setup,
        private ChatController $window,
        private UrlGeneratorInterface $urls,
        private ?Pulse $pulse = null,
        private LoggerInterface $logger = new NullLogger(),
        private ?Speaker $speaker = null,
        private ?Features $features = null,
        private ChatFiles $files = new ChatFiles(),
        private bool $speaks = true,
        private ?ShownData $shown = null,
    ) {
    }

    /**
     * Ce que l'assistant offre ici : les allures, la voix, les pistes, les fichiers.
     */
    public function settings(Request $request): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($request): Response {
            $view = $this->screen->view(self::subjectOf($request->query->getString('subject')), fresh: true) ?? throw new Refused(Response::HTTP_NOT_FOUND);

            return new JsonResponse([
                'revision' => self::REVISION,
                'minimum' => self::MINIMUM,
                'subject' => $view->subject,
                'voice' => $view->voice,
                'speak' => $view->voice && $this->speaks,
                'voiceConversation' => $view->voiceConversation,
                'paces' => array_map(static fn (PaceChoice $pace): array => ['key' => $pace->key, 'label' => $pace->label, 'chosen' => $pace->chosen, 'europe' => $pace->europe], $view->paces),
                'openings' => array_map(static fn (\ArnaudMoncondhuy\Synapse\ChatOpening $opening): array => ['label' => $opening->label, 'message' => $opening->message], $view->openings),
                'abilities' => $view->abilities,
                'files' => ['maxFiles' => ChatController::MAX_FILES, 'maxBytes' => $this->files->maxBytes, 'types' => $this->files->accepted(sounds: true)],
                'whileAnswering' => $view->whileAnswering,
                'searchable' => $this->chat->searchable(),
                'references' => array_map(static fn (array $file): array => ['reference' => $file['reference'], 'name' => $file['name'], 'format' => $file['format']], $view->references),
            ]);
        });
    }

    /**
     * Les fils de la personne sur ce sujet, page par page, avec une recherche ; avec `all`, ceux de
     * tous les sujets dont elle peut parler.
     */
    public function threads(Request $request): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($request): Response {
            $words = trim($request->query->getString('q'));
            $page = max(1, $request->query->getInt('page', 1));
            $trashed = $request->query->getBoolean('trash');

            if ('' !== $words && !$this->chat->searchable()) {
                throw new Refused(Response::HTTP_UNPROCESSABLE_ENTITY, SearchClosed::MESSAGE);
            }

            $found = $request->query->getBoolean('all')
                ? $this->screen->allThreads($words, $page, $trashed)
                : $this->screen->threads(self::subjectOf($request->query->getString('subject')), $words, $page, $trashed) ?? throw new Refused(Response::HTTP_NOT_FOUND);

            return new JsonResponse([
                'conversations' => array_map(self::summary(...), $found['conversations']),
                'more' => $found['more'],
            ]);
        });
    }

    /**
     * Le fil principal de la personne, ouvert au premier appel, comme {@see thread()} le donne.
     */
    public function main(Request $request): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($request): Response {
            $last = self::lastOf($request);

            if (!$this->setup->allows(null)) {
                throw new Refused(Response::HTTP_NOT_FOUND);
            }

            return $this->drawn($this->chat->main($this->setup->purpose(null), $this->setup->account()), $last);
        });
    }

    /**
     * Un fil, message par message, avec ce qui attend l'accord de la personne ; avec `last`, ses
     * derniers messages seulement.
     */
    public function thread(Request $request, string $id): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($request, $id): Response {
            $last = self::lastOf($request);

            return $this->drawn($this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND), $last);
        });
    }

    /**
     * Le nombre de derniers messages demandé ; nul, tout le fil.
     *
     * @return int<1, 500>|null
     */
    private static function lastOf(Request $request): ?int
    {
        if (!$request->query->has('last')) {
            return null;
        }

        $last = filter_var($request->query->all()['last'], \FILTER_VALIDATE_INT);

        return \is_int($last) && $last >= 1 && $last <= self::MOST_MESSAGES ? $last : throw new Refused(Response::HTTP_UNPROCESSABLE_ENTITY, self::NOT_A_LAST);
    }

    /**
     * @param int<1, 500>|null $last
     */
    private function drawn(Conversation $conversation, ?int $last): JsonResponse
    {
        $shown = null === $last ? ['bubbles' => $this->screen->bubblesOf($conversation, false), 'earlier' => false] : $this->screen->lastBubbles($conversation, $last);

        return new JsonResponse(self::summary($conversation) + [
            'pace' => $conversation->pace,
            'answering' => $this->chat->answeringNow($conversation),
            'doing' => $this->chat->answeringNow($conversation) ? $conversation->doing : null,
            'failure' => $conversation->failure,
            'retriable' => $this->screen->retriable($conversation),
            'messages' => array_map(fn (Bubble $bubble): array => $this->message($bubble, $conversation), $shown['bubbles']),
            'earlier' => $shown['earlier'],
            'pending' => null === $conversation->paused ? [] : array_map(static fn (PendingGesture $gesture): array => ['id' => $gesture->id(), 'description' => $gesture->description], PausedAnswer::pending($conversation->paused)),
        ]);
    }

    /**
     * Un message de la personne, et la réponse en lignes JSON. Le corps est un objet JSON — ou un
     * formulaire en plusieurs parties quand il porte des fichiers (`files[]`).
     */
    public function send(Request $request): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($request): Response {
            $body = $this->body($request);
            $id = self::string($body, 'conversation');
            $subject = self::subjectOf(self::string($body, 'subject'));
            $conversation = '' === $id ? null : $this->addressed($id, $subject);
            // Un fil désigné sans son sujet garde le sien.
            $subject = null === $conversation ? $subject : $conversation->subject;
            $text = trim(self::string($body, 'message'));
            $contents = ChatController::attachments($request, audio: true, files: $this->files);

            if (\is_string($contents)) {
                throw new Refused(Response::HTTP_UNPROCESSABLE_ENTITY, $contents);
            }

            $references = \is_array($body['references'] ?? null) ? array_values(array_filter($body['references'], 'is_string')) : [];
            $cited = $this->screen->cited($references, $subject) ?? throw new Refused(Response::HTTP_UNPROCESSABLE_ENTITY, ChatController::NOT_OFFERED);

            if (\count($contents) + \count($cited) > ChatController::MAX_FILES) {
                throw new Refused(Response::HTTP_UNPROCESSABLE_ENTITY, ChatController::TOO_MANY);
            }

            $contents = [...$contents, ...$cited];

            if ('' === $text && [] === $contents) {
                throw new Refused(Response::HTTP_UNPROCESSABLE_ENTITY, ChatController::EMPTY);
            }

            $message = '' === self::string($body, 'id') ? null : self::string($body, 'id');

            if (null !== $message && !Uuid::isValid($message)) {
                throw new Refused(Response::HTTP_UNPROCESSABLE_ENTITY, self::NOT_AN_ID);
            }

            // Un fil inconnu, désigné par un UUID, est un fil que le téléphone a ouvert hors ligne ; un
            // identifiant déjà pris par le fil d'un autre ne se distingue pas d'un fil introuvable.
            if (null === $conversation && ('' === $id || (Uuid::isValid($id) && null === $this->chat->find($id, $this->setup->account()))) && $this->setup->allows($subject)) {
                try {
                    $conversation = $this->chat->open($this->setup->purpose($subject), $this->setup->account(), $subject, '' === $id ? null : $id);
                } catch (\InvalidArgumentException) {
                    throw new Refused(Response::HTTP_NOT_FOUND);
                }
            }

            if (!$conversation instanceof Conversation) {
                throw new Refused(Response::HTTP_NOT_FOUND);
            }

            $pace = $this->screen->declaredPace(self::string($body, 'pace'));

            if (null !== $pace) {
                $conversation = $this->chat->pace($conversation, $pace);
            }

            $instructions = $this->setup->instructions($conversation);

            $dictated = true === ($body['spoken'] ?? null) || '1' === ($body['spoken'] ?? null);

            if ($dictated) {
                $instructions = trim($instructions."\n\n".VoiceLine::INSTRUCTION);
            }

            $said = Message::ofUser(...('' === $text ? $contents : [$text, ...$contents]));

            if ($this->chat->answersLater()) {
                $queued = $this->later(fn () => $this->chosen(fn (): AnswerRequest => $this->chat->sayLater($conversation, $said, $instructions, $this->setup->capabilities($conversation), $this->setup->tools($conversation), $this->setup->purpose($conversation->subject), $message, $dictated)));

                return $this->live($this->chat->follow($queued), $conversation, $queued);
            }

            return $this->live($this->chat->say($conversation, $said, $instructions, $this->setup->capabilities($conversation), $this->setup->tools($conversation), $this->setup->purpose($conversation->subject), $message, $dictated), $conversation);
        });
    }

    /**
     * Le fil où la personne écrit, s'il est à elle, hors de la corbeille, et qu'elle peut parler de
     * son sujet ; un sujet donné doit être le sien.
     */
    private function addressed(string $id, ?string $subject): ?Conversation
    {
        if (null !== $subject) {
            return $this->screen->find($id, $subject);
        }

        $conversation = $this->screen->owned($id);

        return null === $conversation?->trashedAt ? $conversation : null;
    }

    /**
     * Les décisions de la personne sur les gestes qui attendent, et la suite de la réponse.
     */
    public function decide(Request $request, string $id): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($request, $id): Response {
            $conversation = $this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND);
            $body = $this->body($request);
            $decisions = [];

            foreach (\is_array($body['decisions'] ?? null) ? $body['decisions'] : [] as $gesture => $accepted) {
                $decisions[(string) $gesture] = true === $accepted;
            }

            $waiting = null === $conversation->paused ? [] : array_map(static fn (PendingGesture $gesture): string => $gesture->id(), PausedAnswer::pending($conversation->paused));

            if ([] === $waiting || [] !== array_diff($waiting, array_keys($decisions))) {
                throw new Refused(Response::HTTP_CONFLICT, ChatController::NOTHING_WAITING);
            }

            if ($this->chat->answersLater()) {
                $queued = $this->later(fn () => $this->chat->decideLater($conversation, $decisions, $this->setup->instructions($conversation), $this->setup->purpose($conversation->subject)));

                return $this->live($this->chat->follow($queued), $conversation, $queued);
            }

            return $this->live($this->chat->decide($conversation, $decisions, $this->setup->instructions($conversation), $this->setup->purpose($conversation->subject)), $conversation);
        });
    }

    public function retry(Request $request, string $id): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($id): Response {
            $conversation = $this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND);

            if (!$this->screen->retriable($conversation)) {
                throw new Refused(Response::HTTP_CONFLICT, ChatController::NOTHING_TO_RETRY);
            }

            if ($this->chat->answersLater()) {
                $queued = $this->later(fn () => $this->chat->retryLater($conversation, $this->setup->instructions($conversation), $this->setup->capabilities($conversation), $this->setup->tools($conversation), $this->setup->purpose($conversation->subject)));

                return $this->live($this->chat->follow($queued), $conversation, $queued);
            }

            return $this->live($this->chat->retry($conversation, $this->setup->instructions($conversation), $this->setup->capabilities($conversation), $this->setup->tools($conversation), $this->setup->purpose($conversation->subject)), $conversation);
        });
    }

    public function stop(Request $request, string $id): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($id): Response {
            $conversation = $this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND);

            return new Response(null, $this->chat->stop($conversation) ? Response::HTTP_ACCEPTED : Response::HTTP_NO_CONTENT);
        });
    }

    public function rename(Request $request, string $id): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($request, $id): Response {
            $conversation = $this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND);

            return new JsonResponse(self::summary($this->chat->rename($conversation, self::string($this->body($request), 'title'))));
        });
    }

    public function trash(Request $request, string $id): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($id): Response {
            $conversation = $this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND);

            return new JsonResponse(self::summary($this->chat->trash($conversation)));
        });
    }

    public function restore(Request $request, string $id): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($id): Response {
            $conversation = $this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND);

            return new JsonResponse(self::summary($this->chat->restore($conversation)));
        });
    }

    /**
     * Efface pour de bon un fil de la corbeille, avec ses messages et leurs pièces jointes.
     */
    public function remove(Request $request, string $id): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($id): Response {
            $conversation = $this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND);

            if (null === $conversation->trashedAt) {
                throw new Refused(Response::HTTP_CONFLICT, self::NOT_TRASHED);
            }

            $this->chat->remove($conversation);

            return new Response(null, Response::HTTP_NO_CONTENT);
        });
    }

    /**
     * Efface un message du fil — une réponse, entière. Un message déjà effacé l'est encore : le
     * téléphone peut redemander.
     */
    public function forget(Request $request, string $id, string $message): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($id, $message): Response {
            $conversation = $this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND);

            try {
                $this->chat->forget($conversation, $message);
            } catch (\LogicException) {
                throw new Refused(Response::HTTP_CONFLICT, self::BUSY_THREAD);
            }

            return new Response(null, Response::HTTP_NO_CONTENT);
        });
    }

    /**
     * Le son de la phrase qu'une réponse dit à voix haute : celui qui est gardé, ou celui que la voix
     * fait la première fois, et qui se garde alors ; là où l'API ne fait pas parler la voix, le son
     * gardé seulement.
     */
    public function voice(Request $request, string $id, string $message): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($id, $message): Response {
            $conversation = $this->screen->owned($id) ?? throw new Refused(Response::HTTP_NOT_FOUND);
            $kept = $this->chat->voice($conversation, $message);

            if (null !== $kept) {
                return self::sound($kept->bytes, $kept->format);
            }

            $spoken = $this->chat->message($conversation, $message)?->spoken() ?? throw new Refused(Response::HTTP_NOT_FOUND);
            $sound = $this->spoken($spoken);
            $this->chat->keepVoice($conversation, $message, $sound);

            return self::sound($sound, 'audio/wav');
        });
    }

    /**
     * Le fichier joint à un message, comme la fenêtre de discussion le donne.
     */
    public function file(Request $request, string $id, string $message, int $place): Response
    {
        return $this->refusal($request) ?? $this->window->file($request, $id, $message, $place);
    }

    /**
     * Une phrase lue à voix haute, en WAV. Introuvable là où la voix n'est pas offerte.
     */
    public function speak(Request $request): Response
    {
        return $this->refusal($request) ?? $this->guarded(function () use ($request): Response {
            return self::sound($this->spoken(self::string($this->body($request), 'text')), 'audio/wav');
        });
    }

    /**
     * La phrase dite par la voix, en WAV.
     *
     * @throws Refused là où la voix n'est pas offerte, quand elle échoue ou qu'il n'y a rien à dire
     */
    private function spoken(string $text): string
    {
        $account = $this->setup->account();

        if (!$this->speaks || null === $this->speaker || false === $this->features?->enabled(Feature::Voice, $account)) {
            throw new Refused(Response::HTTP_NOT_FOUND);
        }

        try {
            $sound = $this->speaker->say($text, new CallContext($account));
        } catch (CeilingReached) {
            throw new Refused(Response::HTTP_TOO_MANY_REQUESTS, 'La lecture à voix haute a atteint sa limite de dépense.');
        } catch (Refused $refused) {
            throw $refused;
        } catch (\Throwable $failure) {
            // Le texte lu ne s'écrit jamais au journal : il peut porter des données personnelles.
            $this->logger->warning('La lecture à voix haute a échoué : {error}.', ['error' => $failure::class]);

            throw new Refused(Response::HTTP_BAD_GATEWAY, 'La lecture à voix haute est indisponible.');
        }

        if (null === $sound) {
            throw new Refused(Response::HTTP_UNPROCESSABLE_ENTITY, 'Il n\'y a rien à lire.');
        }

        return $sound;
    }

    private static function sound(string $bytes, string $format): Response
    {
        return new Response($bytes, Response::HTTP_OK, ['Content-Type' => $format, 'Cache-Control' => 'no-store']);
    }

    /**
     * Ce que fait le paquet avec un identifiant choisi par le téléphone ; un identifiant qui n'est
     * pas un UUID, ou qui est déjà pris, se dit en refus.
     *
     * @template T
     *
     * @param \Closure(): T $action
     *
     * @return T
     */
    private function chosen(\Closure $action): mixed
    {
        try {
            return $action();
        } catch (\InvalidArgumentException $taken) {
            throw new Refused(Response::HTTP_UNPROCESSABLE_ENTITY, $taken->getMessage());
        }
    }

    /**
     * Confie la réponse à la file ; une réponse déjà en cours dans le fil se dit en refus.
     *
     * @param \Closure(): AnswerRequest $queue
     */
    private function later(\Closure $queue): AnswerRequest
    {
        try {
            return $queue();
        } catch (AnswerFailed $busy) {
            throw new Refused(Response::HTTP_CONFLICT, $busy->getMessage());
        }
    }

    /**
     * Le refus d'une requête qui ne dit pas sa révision, ou en dit une trop ancienne.
     */
    private function refusal(Request $request): ?Response
    {
        $revision = $request->headers->get(self::HEADER);

        if (null === $revision || 1 !== preg_match('/^\d+$/', $revision)) {
            return self::error(Response::HTTP_BAD_REQUEST, self::NO_CONTRACT);
        }

        return (int) $revision < self::MINIMUM ? self::error(Response::HTTP_UPGRADE_REQUIRED, self::OUTDATED) : null;
    }

    /**
     * @param \Closure(): Response $action
     */
    private function guarded(\Closure $action): Response
    {
        try {
            $response = $action();
        } catch (Refused $refused) {
            return self::error($refused->status, $refused->getMessage());
        }

        $response->headers->set(self::HEADER, (string) self::REVISION);

        return $response;
    }

    /**
     * @param \Generator<int, object, mixed, Answer> $live
     */
    private function live(\Generator $live, Conversation $conversation, ?AnswerRequest $queued = null): Response
    {
        $chat = $this->chat;
        $id = $conversation->id;
        $response = LiveAnswer::lines($live, static function (Answer $answer) use ($chat, $id, $conversation, $queued): array {
            $kept = $chat->find($id, $conversation->account);

            // La personne a pu écrire depuis : la réponse demandée n'est alors plus la dernière du fil.
            $last = null === $queued ? null : $chat->answerTo($queued);
            $spoken = $last?->spoken();

            foreach (null === $kept || null !== $last ? [] : $chat->messages($kept, false) as $row) {
                $last = MessageRole::Assistant === $row->role ? $row : $last;
                $spoken = MessageRole::Tool === $row->role ? $spoken : $row->spoken();
            }

            return [
                'answer' => VoiceLine::removedFrom($answer->text()),
                'spoken' => VoiceLine::of($answer->text()) ?? $spoken,
                'conversation' => $id,
                'title' => null === $kept ? '' : $kept->title,
                'message' => $last?->id,
            ];
        }, $this->logger, $this->pulse);
        $response->headers->set('Synapse-Conversation', $id);

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function message(Bubble $bubble, Conversation $conversation): array
    {
        $data = [] === $bubble->data || null === $bubble->id ? $bubble->data : ($this->shown?->shown($conversation, $bubble->id, $bubble->data) ?? $bubble->data);

        return [
            'id' => $bubble->id,
            'role' => $bubble->role,
            'text' => Bubble::THEIRS === $bubble->role ? VoiceLine::removedFrom($bubble->text) : $bubble->text,
            'at' => $bubble->at->format(\DATE_ATOM),
            'files' => array_map($this->described(...), $bubble->files),
            'spoken' => $bubble->spoken,
            'voice' => null === $bubble->spoken || null === $bubble->id || !($this->speaks || $bubble->voiced) ? null : $this->urls->generate('synapse_api_voice', ['id' => $conversation->id, 'message' => $bubble->id]),
            'posted' => $bubble->posted,
            'dictated' => $bubble->dictated,
            'data' => [] === $data ? null : $data,
            'trace' => array_map(fn (TraceLine $line): array => ['label' => $line->label, 'state' => $line->state]
                + (null === $line->code ? [] : ['code' => $line->code, 'result' => $line->result])
                + (null === $line->page ? [] : ['page' => ['steps' => $line->page->steps, 'url' => $line->page->url, 'title' => $line->page->title, 'image' => null === $line->page->image ? null : $this->described($line->page->image)]]), $bubble->trace),
            'sources' => array_map(static fn (WebSource $source): array => $source->toArray(), $bubble->sources),
            'choices' => $bubble->choices,
            'decided' => $bubble->decided,
        ];
    }

    /**
     * @return array{name: string, image: bool, format: string, read: ?string, url: string}
     */
    private function described(BubbleFile $file): array
    {
        return [
            'name' => $file->name,
            'image' => $file->image,
            'format' => $file->format,
            'read' => $file->read,
            'url' => $file->url ?? $this->urls->generate('synapse_api_file', ['id' => $file->conversation, 'message' => $file->message, 'place' => $file->place]),
        ];
    }

    /**
     * @return array{id: string, title: string, subject: ?string, lastActiveAt: string, trashed: bool, trashedAt: ?string, main: bool}
     */
    private static function summary(Conversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'subject' => $conversation->subject,
            'lastActiveAt' => $conversation->lastActiveAt->format(\DATE_ATOM),
            'trashed' => null !== $conversation->trashedAt,
            'trashedAt' => $conversation->trashedAt?->format(\DATE_ATOM),
            'main' => $conversation->main,
        ];
    }

    /**
     * Le corps de la requête : un objet JSON, ou les champs d'un formulaire en plusieurs parties.
     *
     * @return array<mixed>
     */
    private function body(Request $request): array
    {
        if (str_starts_with((string) $request->headers->get('Content-Type'), 'multipart/form-data')) {
            return $request->request->all();
        }

        $body = json_decode($request->getContent() ?: '{}', true);

        return \is_array($body) ? $body : throw new Refused(Response::HTTP_BAD_REQUEST, self::NOT_JSON);
    }

    /**
     * @param array<mixed> $body
     */
    private static function string(array $body, string $key): string
    {
        return \is_string($body[$key] ?? null) ? $body[$key] : '';
    }

    private static function subjectOf(string $subject): ?string
    {
        return '' === $subject ? null : $subject;
    }

    private static function error(int $status, string $message): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status, [self::HEADER => (string) self::REVISION]);
    }
}
