<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\Agent\Speaker;
use ArnaudMoncondhuy\Synapse\Bridge\Http\LiveAnswer;
use ArnaudMoncondhuy\Synapse\Bridge\Http\Pulse;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\AnswerFailed;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversation\FileReading;
use ArnaudMoncondhuy\Synapse\Conversation\PausedAnswer;
use ArnaudMoncondhuy\Synapse\Conversation\ReadFile;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\ImageThumbnail;
use ArnaudMoncondhuy\Synapse\VoiceLine;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * Les adresses de la fenêtre de discussion.
 *
 * Les pages se lisent sans jeton ; tout ce qui écrit — parler, décider, renommer, jeter — en
 * demande un, celui que les éléments posent sur leurs formulaires.
 */
final readonly class ChatController
{
    public const string TOKEN = 'synapse_chat';

    public const int MAX_FILES = 5;

    public const int MAX_BYTES = 10 * 1024 * 1024;

    public const string EMPTY = 'Écrivez un message ou joignez un fichier.';

    public const string EXPIRED = 'La page a expiré. Rechargez-la, puis renvoyez votre message.';

    public const string TOO_MANY = 'Vous pouvez joindre cinq fichiers au plus à un message.';

    public const string NOT_ACCEPTED = 'Ce fichier ne peut pas être joint : seules les images (JPEG, PNG, GIF, WebP) et les PDF de 10 Mo au plus le peuvent.';

    public const string NOT_ACCEPTED_WITH_AUDIO = 'Ce fichier ne peut pas être joint : seuls les images (JPEG, PNG, GIF, WebP), les PDF et les sons (MP3, M4A, AAC, Ogg, Opus, WebM, WAV, FLAC) de 10 Mo au plus le peuvent.';

    public const string NOT_OFFERED = 'Ce fichier ne peut pas être joint : il n\'est pas proposé ici, ou vous n\'y avez plus accès.';

    public const string NOTHING_WAITING = 'Rien n\'attend plus votre accord dans cette conversation : rechargez la page.';

    public const string NOTHING_TO_RETRY = 'Il n\'y a rien à refaire dans cette conversation : rechargez la page.';

    /** Les formats qu'un fichier joint peut avoir, et ce qu'il devient pour le modèle. */
    private const array ACCEPTED = [
        'image/jpeg' => Image::class,
        'image/png' => Image::class,
        'image/gif' => Image::class,
        'image/webp' => Image::class,
        'application/pdf' => Document::class,
    ];

    /** Les sons qu'une application de téléphone peut joindre en plus : un vocal enregistré. */
    private const array AUDIO = [
        'audio/mpeg' => Audio::class,
        'audio/mp4' => Audio::class,
        'audio/x-m4a' => Audio::class,
        'audio/aac' => Audio::class,
        'audio/ogg' => Audio::class,
        'audio/opus' => Audio::class,
        'audio/webm' => Audio::class,
        'audio/wav' => Audio::class,
        'audio/x-wav' => Audio::class,
        'audio/flac' => Audio::class,
    ];

    /**
     * @param string $layout le gabarit que la page entière étend
     */
    public function __construct(
        private Chat $chat,
        private ChatScreen $screen,
        private ChatSetup $setup,
        private Environment $twig,
        private CsrfTokenManagerInterface $tokens,
        private UrlGeneratorInterface $urls,
        private string $layout,
        private ?Pulse $pulse = null,
        private LoggerInterface $logger = new NullLogger(),
        private ?Speaker $speaker = null,
        private ?Features $features = null,
        private ClockInterface $clock = new NativeClock(),
        private ?FileReading $reading = null,
    ) {
    }

    /**
     * La phrase d'une réponse, lue à voix haute : un fichier WAV. Introuvable là où la voix n'est
     * pas offerte à la personne.
     */
    public function speak(Request $request): Response
    {
        if (!$this->tokenValid($request)) {
            return self::refused(self::EXPIRED, Response::HTTP_FORBIDDEN);
        }

        $account = $this->setup->account();

        if (null === $this->speaker || false === $this->features?->enabled(Feature::Voice, $account)) {
            throw new NotFoundHttpException();
        }

        try {
            $sound = $this->speaker->say($request->request->getString('text'), new CallContext($account));
        } catch (CeilingReached) {
            return self::refused('La lecture à voix haute a atteint sa limite de dépense.', Response::HTTP_TOO_MANY_REQUESTS);
        } catch (\Throwable $failure) {
            // Le texte lu ne s'écrit jamais au journal : il peut porter des données personnelles.
            $this->logger->warning('La lecture à voix haute a échoué : {error}.', ['error' => $failure::class]);

            return self::refused('La lecture à voix haute est indisponible.', Response::HTTP_BAD_GATEWAY);
        }

        if (null === $sound) {
            return self::refused('Il n\'y a rien à lire.');
        }

        return new Response($sound, Response::HTTP_OK, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'no-store']);
    }

    public function page(Request $request): Response
    {
        $view = $this->seen($this->view($request));

        return new Response($this->twig->render('@Synapse/chat/page.html.twig', ['chat' => $view, 'synapse_layout' => $this->layout]));
    }

    /**
     * La conversation seule, pour la page qui change de fil sans se recharger.
     */
    public function thread(Request $request): Response
    {
        return new Response($this->twig->render('@Synapse/chat/_conversation.html.twig', ['chat' => $this->seen($this->view($request))]));
    }

    /**
     * La liste des fils seule, pour la page qui la redessine quand un fil change de nom.
     */
    public function list(Request $request): Response
    {
        return new Response($this->twig->render('@Synapse/chat/elements/_list.html.twig', ['chat' => $this->view($request)]));
    }

    /**
     * Le fichier joint à un message, pour le montrer ou l'ouvrir. Un format que la fenêtre
     * n'accepte pas ne s'ouvre pas dans la page : il se télécharge. Avec « vignette », une image
     * vient en petite copie.
     */
    public function file(Request $request, string $id, string $message, int $place): Response
    {
        $attachment = $this->screen->attachment($id, $message, $place) ?? throw new NotFoundHttpException();
        $shown = \array_key_exists($attachment->format, self::ACCEPTED + self::AUDIO);
        $thumbnail = $shown && $attachment->image() && $request->query->getBoolean('vignette') ? ImageThumbnail::of($attachment->bytes) : null;
        $response = new Response($thumbnail['bytes'] ?? $attachment->bytes, Response::HTTP_OK, [
            'Content-Type' => $thumbnail['format'] ?? ($shown ? $attachment->format : 'application/octet-stream'),
            'Content-Security-Policy' => 'sandbox; default-src \'none\'; img-src \'self\'; style-src \'unsafe-inline\'',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition($shown ? 'inline' : 'attachment', '' === $attachment->name ? 'fichier' : str_replace(['/', '\\'], '_', $attachment->name), self::ascii($attachment->name)));
        $response->setPrivate();
        $response->setMaxAge(3600);

        return $response;
    }

    public function send(Request $request): Response
    {
        if (!$this->tokenValid($request)) {
            return self::refused(self::EXPIRED, Response::HTTP_FORBIDDEN);
        }

        $subject = self::subjectOf($request->request->getString('subject'));
        $text = trim($request->request->getString('message'));
        $contents = self::attachments($request, reading: $this->reading);

        if (\is_string($contents)) {
            return self::refused($contents);
        }

        $cited = $this->screen->cited(array_values(array_filter($request->request->all('references'), 'is_string')), $subject);

        if (null === $cited) {
            return self::refused(self::NOT_OFFERED);
        }

        if (\count($contents) + \count($cited) > self::MAX_FILES) {
            return self::refused(self::TOO_MANY);
        }

        $contents = [...$contents, ...$cited];

        if ('' === $text && [] === $contents) {
            return self::refused(self::EMPTY);
        }

        $id = $request->request->getString('conversation');
        $conversation = '' === $id ? $this->opened($subject) : $this->screen->find($id, $subject);

        if (!$conversation instanceof Conversation) {
            throw new NotFoundHttpException();
        }

        $pace = $this->screen->declaredPace($request->request->getString('pace'));

        if (null !== $pace) {
            $conversation = $this->chat->pace($conversation, $pace);
        }

        $said = Message::ofUser(...('' === $text ? $contents : [$text, ...$contents]));
        $instructions = $this->setup->instructions($conversation);
        $dictated = $request->request->getBoolean('spoken');

        if ($dictated && $this->voiceOffered()) {
            $instructions = trim($instructions."\n\n".VoiceLine::INSTRUCTION);
        }

        if ($this->chat->answersLater()) {
            try {
                $queued = $this->chat->sayLater($conversation, $said, $instructions, $this->setup->capabilities($conversation), $this->setup->tools($conversation), $this->setup->purpose($conversation->subject), dictated: $dictated);
            } catch (AnswerFailed $busy) {
                return self::refused($busy->getMessage(), Response::HTTP_CONFLICT);
            }

            return $this->live($this->chat->follow($queued), $conversation);
        }

        $live = $this->chat->say($conversation, $said, $instructions, $this->setup->capabilities($conversation), $this->setup->tools($conversation), $this->setup->purpose($conversation->subject), dictated: $dictated);

        return $this->live($live, $conversation);
    }

    public function decide(Request $request, string $id): Response
    {
        if (!$this->tokenValid($request)) {
            return self::refused(self::EXPIRED, Response::HTTP_FORBIDDEN);
        }

        $conversation = $this->screen->owned($id) ?? throw new NotFoundHttpException();
        $decisions = [];

        foreach ($request->request->all('decisions') as $gesture => $accepted) {
            $decisions[(string) $gesture] = '1' === $accepted;
        }

        $waiting = null === $conversation->paused ? [] : array_map(static fn (PendingGesture $gesture): string => $gesture->id(), PausedAnswer::pending($conversation->paused));

        // Les décisions se vérifient avant que le flux ne s'ouvre : une décision qui manque se dit
        // en réponse ordinaire, et non au milieu d'une réponse déjà commencée.
        if ([] === $waiting || [] !== array_diff($waiting, array_keys($decisions))) {
            return self::refused(self::NOTHING_WAITING, Response::HTTP_CONFLICT);
        }

        if ($this->chat->answersLater()) {
            try {
                return $this->live($this->chat->follow($this->chat->decideLater($conversation, $decisions, $this->setup->instructions($conversation), $this->setup->purpose($conversation->subject))), $conversation);
            } catch (AnswerFailed $busy) {
                return self::refused($busy->getMessage(), Response::HTTP_CONFLICT);
            }
        }

        return $this->live($this->chat->decide($conversation, $decisions, $this->setup->instructions($conversation), $this->setup->purpose($conversation->subject)), $conversation);
    }

    /**
     * Demande l'arrêt de la réponse en cours ; elle s'arrête à son prochain pas, dans la requête
     * qui la donne.
     */
    public function stop(Request $request, string $id): Response
    {
        if (!$this->tokenValid($request)) {
            return self::refused(self::EXPIRED, Response::HTTP_FORBIDDEN);
        }

        $conversation = $this->screen->owned($id) ?? throw new NotFoundHttpException();

        return new Response(null, $this->chat->stop($conversation) ? Response::HTTP_ACCEPTED : Response::HTTP_NO_CONTENT);
    }

    /**
     * Refait la réponse au dernier message de la personne, en direct.
     */
    public function retry(Request $request, string $id): Response
    {
        if (!$this->tokenValid($request)) {
            return self::refused(self::EXPIRED, Response::HTTP_FORBIDDEN);
        }

        $conversation = $this->screen->owned($id) ?? throw new NotFoundHttpException();

        if (!$this->screen->retriable($conversation)) {
            return self::refused(self::NOTHING_TO_RETRY, Response::HTTP_CONFLICT);
        }

        if ($this->chat->answersLater()) {
            try {
                return $this->live($this->chat->follow($this->chat->retryLater($conversation, $this->setup->instructions($conversation), $this->setup->capabilities($conversation), $this->setup->tools($conversation), $this->setup->purpose($conversation->subject))), $conversation);
            } catch (AnswerFailed $busy) {
                return self::refused($busy->getMessage(), Response::HTTP_CONFLICT);
            }
        }

        return $this->live($this->chat->retry($conversation, $this->setup->instructions($conversation), $this->setup->capabilities($conversation), $this->setup->tools($conversation), $this->setup->purpose($conversation->subject)), $conversation);
    }

    /**
     * Tous les fils de la personne sur ce sujet, page par page, avec une recherche dans leur titre
     * et leurs messages.
     */
    public function threads(Request $request): Response
    {
        $subject = self::subjectOf($request->query->getString('subject'));
        $words = trim($request->query->getString('q'));
        $page = max(1, $request->query->getInt('page', 1));
        $inTrash = $request->query->getBoolean('corbeille');
        $found = $this->screen->threads($subject, $words, $page, $inTrash) ?? throw new NotFoundHttpException();

        return new Response($this->twig->render('@Synapse/threads/page.html.twig', [
            'synapse_layout' => $this->layout,
            'subject' => $subject,
            'words' => $words,
            'page' => $page,
            'conversations' => $found['conversations'],
            'more' => $found['more'],
            'trashed' => $request->query->has('supprimees') ? $request->query->getInt('supprimees') : null,
            'restored' => $request->query->has('restaurees') ? $request->query->getInt('restaurees') : null,
            'in_trash' => $inTrash,
        ]));
    }

    /**
     * Met à la corbeille les fils cochés, puis revient à la liste, à la même recherche.
     */
    public function trashMany(Request $request): Response
    {
        if (!$this->tokenValid($request)) {
            throw new NotFoundHttpException();
        }

        $ids = array_values(array_filter($request->request->all('ids'), static fn (mixed $id): bool => \is_string($id)));
        $subject = self::subjectOf($request->request->getString('subject'));
        $trashed = $this->screen->trashMany($ids);

        return new RedirectResponse($this->urls->generate('synapse_chat_threads', array_filter([
            'subject' => $subject,
            'q' => trim($request->request->getString('q')),
            'supprimees' => $trashed,
        ], static fn (string|int|null $value): bool => null !== $value && '' !== $value)), Response::HTTP_SEE_OTHER);
    }

    /**
     * Sort de la corbeille les fils cochés, puis revient à la corbeille, à la même recherche.
     */
    public function restoreMany(Request $request): Response
    {
        if (!$this->tokenValid($request)) {
            throw new NotFoundHttpException();
        }

        $ids = array_values(array_filter($request->request->all('ids'), static fn (mixed $id): bool => \is_string($id)));
        $subject = self::subjectOf($request->request->getString('subject'));
        $restored = $this->screen->restoreMany($ids);

        return new RedirectResponse($this->urls->generate('synapse_chat_threads', array_filter([
            'subject' => $subject,
            'q' => trim($request->request->getString('q')),
            'corbeille' => 1,
            'restaurees' => $restored,
        ], static fn (string|int|null $value): bool => null !== $value && '' !== $value)), Response::HTTP_SEE_OTHER);
    }

    public function rename(Request $request, string $id): Response
    {
        $conversation = $this->written($request, $id);
        $this->chat->rename($conversation, $request->request->getString('title'));

        return $this->back($request, $conversation->subject, $conversation->id);
    }

    /**
     * Le fil de la personne, en Markdown, à garder ou à transmettre. Introuvable s'il est à la
     * corbeille.
     */
    public function export(string $id): Response
    {
        $conversation = $this->screen->owned($id);

        if (null === $conversation || null !== $conversation->trashedAt) {
            throw new NotFoundHttpException();
        }

        $response = new Response(ThreadExport::markdown($conversation, $this->screen->bubblesOf($conversation), $this->clock->now()), Response::HTTP_OK, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', ThreadExport::fileName($conversation)));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    public function trash(Request $request, string $id): Response
    {
        $conversation = $this->written($request, $id);
        $this->chat->trash($conversation);

        return $this->back($request, $conversation->subject, null);
    }

    /**
     * @param \Generator<int, object, mixed, Answer> $live
     */
    private function live(\Generator $live, Conversation $conversation): Response
    {
        $screen = $this->screen;
        $chat = $this->chat;
        $twig = $this->twig;
        $id = $conversation->id;
        $response = LiveAnswer::of($live, static function (Answer $answer) use ($screen, $chat, $twig, $id, $conversation): array {
            $kept = $chat->find($id, $conversation->account);

            if (null !== $kept && !connection_aborted()) {
                $chat->markRead($kept);
            }

            $last = null === $kept ? null : $screen->lastAnswer($kept);

            return [
                'html' => $screen->answerHtml(VoiceLine::removedFrom($answer->text())),
                'spoken' => VoiceLine::of($answer->text()),
                'trace' => $twig->render('@Synapse/chat/elements/_trace.html.twig', ['trace' => $last->trace ?? []]).$twig->render('@Synapse/chat/elements/_sources.html.twig', ['sources' => $last->sources ?? []]),
                'choices' => $twig->render('@Synapse/chat/elements/_choices.html.twig', ['choices' => $last->choices ?? []]),
                'drawn' => self::drawn($twig, $last->files ?? []),
                'before' => array_map(static fn (Bubble $bubble): array => [
                    'html' => $bubble->html,
                    'trace' => $twig->render('@Synapse/chat/elements/_trace.html.twig', ['trace' => $bubble->trace]).$twig->render('@Synapse/chat/elements/_sources.html.twig', ['sources' => $bubble->sources]),
                    'drawn' => self::drawn($twig, $bubble->files),
                ], null === $kept ? [] : $screen->earlierAnswers($kept)),
                'conversation' => $id,
                'title' => null === $kept ? '' : $kept->title,
            ];
        }, $this->logger, $this->pulse);
        $response->headers->set('Synapse-Conversation', $id);

        return $response;
    }

    private function voiceOffered(): bool
    {
        return null !== $this->speaker && false !== $this->features?->enabled(Feature::Voice, $this->setup->account());
    }

    /**
     * La page montre le fil ouvert : sa dernière réponse est vue.
     */
    private function seen(ChatView $view): ChatView
    {
        if (null !== $view->conversation) {
            $this->chat->markRead($view->conversation);
        }

        return $view;
    }

    private function view(Request $request): ChatView
    {
        $id = $request->query->getString('conversation');

        return $this->screen->view(
            self::subjectOf($request->query->getString('subject')),
            '' === $id ? null : $id,
            $request->query->getBoolean('fresh'),
        ) ?? throw new NotFoundHttpException();
    }

    private function opened(?string $subject): ?Conversation
    {
        return $this->setup->allows($subject) ? $this->chat->open($this->setup->purpose($subject), $this->setup->account(), $subject) : null;
    }

    private function written(Request $request, string $id): Conversation
    {
        if (!$this->tokenValid($request)) {
            throw new NotFoundHttpException();
        }

        return $this->screen->owned($id) ?? throw new NotFoundHttpException();
    }

    /**
     * Retour à la page d'où vient le formulaire, quand elle est de ce site ; sinon à la page entière.
     */
    private function back(Request $request, ?string $subject, ?string $conversation): Response
    {
        $back = $request->request->getString('back');

        if ('' !== $back && str_starts_with($back, '/') && !str_starts_with($back, '//')) {
            return new RedirectResponse($back);
        }

        return new RedirectResponse($this->urls->generate('synapse_chat', array_filter(['subject' => $subject, 'conversation' => $conversation], static fn (?string $value): bool => null !== $value)));
    }

    private function tokenValid(Request $request): bool
    {
        return $this->tokens->isTokenValid(new CsrfToken(self::TOKEN, $request->request->getString('_token')));
    }

    /**
     * Les fichiers envoyés (`files[]`), chacun avec le texte que l'application en a peut-être déjà
     * lu (`read[]`, à la même place) : il part alors au modèle à la place du fichier. Sans texte
     * donné, un PDF est lu sur le serveur quand la discussion le demande (`$reading`).
     *
     * @param bool $audio les sons sont admis aussi
     *
     * @return list<ContentInterface>|string les pièces jointes, ou la phrase qui dit pourquoi elles sont refusées
     */
    public static function attachments(Request $request, bool $audio = false, ?FileReading $reading = null): array|string
    {
        $accepted = $audio ? self::ACCEPTED + self::AUDIO : self::ACCEPTED;
        $read = $request->request->all('read');
        $files = array_values(array_filter($request->files->all('files'), static fn (mixed $file): bool => $file instanceof UploadedFile));

        if (\count($files) > self::MAX_FILES) {
            return self::TOO_MANY;
        }

        $contents = [];

        foreach ($files as $place => $file) {
            $format = $file->isValid() && $file->getSize() <= self::MAX_BYTES ? mime_content_type($file->getPathname()) : false;
            $class = false === $format ? null : ($accepted[$format] ?? null);

            if (null === $class) {
                return $audio ? self::NOT_ACCEPTED_WITH_AUDIO : self::NOT_ACCEPTED;
            }

            // Le chemin ne sert qu'à garder le nom du fichier tel que la personne l'a choisi.
            $content = new $class((string) file_get_contents($file->getPathname()), $format, $file->getClientOriginalName());
            $text = \is_string($read[$place] ?? null) ? trim($read[$place]) : '';
            $contents[] = '' !== $text ? new ReadFile($content, $text) : ($reading?->read($content) ?? $content);
        }

        return $contents;
    }

    /**
     * Les formats qu'un fichier joint peut avoir.
     *
     * @param bool $audio avec les sons, qu'une application de téléphone peut joindre
     *
     * @return list<string>
     */
    public static function acceptedFormats(bool $audio = false): array
    {
        return array_keys($audio ? self::ACCEPTED + self::AUDIO : self::ACCEPTED);
    }

    private static function subjectOf(string $subject): ?string
    {
        return '' === $subject ? null : $subject;
    }

    private static function refused(string $message, int $status = Response::HTTP_UNPROCESSABLE_ENTITY): Response
    {
        return new JsonResponse(['message' => $message], $status);
    }

    /**
     * Le nom réduit aux caractères qu'un vieil en-tête comprend, pour qui ne lit pas l'autre.
     */
    private static function ascii(string $name): string
    {
        $plain = preg_replace('/[^\x20-\x7e]|[\/\\\\%"]/', '_', $name) ?? '';

        return '' === $plain ? 'fichier' : $plain;
    }

    /**
     * Les images que l'IA a dessinées pour une réponse, rendues comme la page les montre.
     *
     * @param list<BubbleFile> $files
     */
    private static function drawn(Environment $twig, array $files): string
    {
        return implode('', array_map(static fn (BubbleFile $file): string => $twig->render('@Synapse/chat/elements/_file.html.twig', ['name' => $file->name, 'url' => $file->url, 'image' => true, 'made' => true]), array_filter($files, static fn (BubbleFile $file): bool => $file->made)));
    }
}
