<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\ActingAccount;
use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\BriefReading;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\EmbeddingMismatch;
use ArnaudMoncondhuy\Synapse\EmbeddingResult;
use ArnaudMoncondhuy\Synapse\EmbeddingTask;
use ArnaudMoncondhuy\Synapse\EmbeddingText;
use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\MissingProviderKey;
use ArnaudMoncondhuy\Synapse\ModelProbe;
use ArnaudMoncondhuy\Synapse\ModelRests;
use ArnaudMoncondhuy\Synapse\ModelRoute;
use ArnaudMoncondhuy\Synapse\ModelUnavailable;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\NoAbleModel;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Origins;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\PrivateNames;
use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use ArnaudMoncondhuy\Synapse\PublicText;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\QuotaRetry;
use ArnaudMoncondhuy\Synapse\ResearchFinding;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Safeguards;
use ArnaudMoncondhuy\Synapse\SecretMask;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\UnfinishedAnswer;
use ArnaudMoncondhuy\Synapse\UnsupportedCapability;
use ArnaudMoncondhuy\Synapse\Usage;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\ClockInterface as SleepingClock;
use Symfony\Component\Uid\Uuid;

/**
 * La seule porte vers les modèles.
 *
 * Chaque appel dit à quoi il sert. La porte choisit le modèle qui tient le rôle de cet usage,
 * lui dit combien réfléchir, vérifie les plafonds, envoie, et écrit l'appel au journal avec ce
 * qu'il a coûté : qu'il ait répondu, échoué ou été refusé.
 *
 * Un appel se compte dès que la réponse est arrivée, même si elle ne se lit pas ensuite ; un
 * appel que le fournisseur rejette par une erreur ne se paie pas.
 *
 * Quand le fournisseur ne peut pas servir le modèle du rôle (modèle introuvable, quota, panne,
 * fournisseur injoignable), l'appel passe au repli suivant, et chaque essai s'écrit au journal.
 * Un accès refusé vaut pour la plateforme qui refuse : ses autres replis sont sautés, et le premier
 * d'une autre plateforme est essayé. Une réponse arrivée, refusée ou une demande mal formée n'en
 * essaie aucun. Un modèle retiré, ou
 * servi hors de la zone de l'usage, n'est jamais essayé.
 *
 * Ce qu'un appel porte (une image, un PDF, un son, une vidéo, des outils) et ce que son usage dit de
 * ses besoins ({@see NeedsAbilities}) ne vont qu'à un modèle qui sait les prendre, d'après le
 * catalogue du paquet : un modèle qui ne sait pas est sauté au profit du premier
 * modèle de secours qui sait, sinon du premier modèle des réglages qui sait et produit la même
 * chose. Un modèle dont le catalogue ne connaît pas les compétences est cru capable. Un modèle
 * forcé par le contexte n'est jamais remplacé.
 *
 * Un usage peut demander qu'un quota atteint fasse d'abord attendre, puis redemander le même modèle
 * ({@see QuotaRetry}) : chaque essai s'écrit au journal, et le modèle n'est compté en échec qu'une
 * fois. La demande garde sa place parmi celles de la personne pendant la pause, et repasse les
 * plafonds avant chaque nouvel essai.
 *
 * Un modèle qui échoue de suite par la faute de son fournisseur est mis de côté, d'après les
 * réglages : il est sauté au profit de ses secours pendant une pause qui s'allonge à chaque nouvel
 * échec, puis un seul appel le réessaie. Une réussite efface son compte. Un modèle de côté sans
 * autre choix est essayé quand même.
 *
 * Une réponse de Claude qui n'a pas tenu la forme imposée se paie, ne se rend jamais, et se
 * redemande une fois au même modèle, puis à chaque repli ({@see UnfinishedAnswer}).
 */
final readonly class Gateway implements ModelProbe
{
    /** Ce qu'un appel d'empreintes dit au fournisseur : un morceau à ranger ou une recherche ({@see EmbeddingTask}). */
    public const string EMBEDDING_TASK = 'synapse_embedding_task';

    /** Le titre de chaque texte d'un appel d'empreintes, dans l'ordre des textes, nul quand il n'en a pas. */
    public const string EMBEDDING_TITLES = 'synapse_embedding_titles';

    /** La longueur d'empreinte demandée, quand elle n'est pas celle du modèle. */
    public const string EMBEDDING_DIMENSIONS = 'synapse_embedding_dimensions';

    /** Combien de textes partent en un appel d'empreintes, quand la plateforme ne le dit pas. */
    public const int EMBEDDING_BATCH = 50;

    /**
     * La clé des métadonnées d'une réponse entière où la porte écrit le modèle qui a répondu, sous
     * le nom de son fournisseur : un repli peut avoir servi à la place du premier modèle.
     */
    public const string ANSWERED_BY = 'synapse_model';

    /** La clé des métadonnées d'une réponse entière où la porte écrit les recherches sur internet faites (`list<string>`). */
    public const string SEARCHED = 'synapse_searched';

    /** La clé des métadonnées d'une réponse entière où la porte écrit les pages trouvées en cherchant (`list<WebSource>`). */
    public const string FOUND = 'synapse_found';

    /**
     * L'option d'un appel qui borne ses recherches sur internet, quand le fournisseur sait les
     * compter (Claude) ; un autre cherche à son idée. La borne de l'usage dans les réglages
     * (`purposes.<usage>.searches`) vaut pour toute la réponse : l'appel peut demander moins que ce
     * qu'il en reste, jamais plus.
     */
    public const string MAX_SEARCHES = 'synapse_max_searches';

    /**
     * L'option d'un appel qui dit ce qu'il peut coûter au plus : un nombre dans la monnaie des
     * plafonds, ou une somme (`Money`) qui s'y ramène. Les plafonds la comptent avant que l'appel
     * parte, avec ce qui est déjà dépensé ; un appel coupé après son envoi se compte à ce prix.
     */
    public const string ESTIMATE = 'synapse_estimate';

    /**
     * L'option d'un appel qui interdit au modèle d'appeler un outil pour cette réponse, les outils
     * restant déclarés : il doit répondre avec ce qu'il a.
     */
    public const string NO_MORE_TOOLS = 'synapse_no_more_tools';

    /**
     * L'option d'un appel qui dit si son début se relira : vrai, Claude le garde en cache pour
     * l'appel suivant ; faux, rien n'est gardé ; absente, il est gardé quand l'appel offre des
     * outils, donc quand il peut repartir au modèle derrière le même début. Écrire ce cache se
     * paie plus cher que de ne rien garder : un appel qui ne repart pas n'en écrit pas.
     */
    public const string CACHED = 'synapse_cached';

    /**
     * L'option d'un appel qui dit combien la réponse peut varier : un nombre, de 0 (le moins) à 2.
     * Chaque modèle essayé la reçoit dans les mots de son fournisseur, ramenée à 1 au plus pour
     * Claude ; un modèle qui la refuse répond sans elle.
     */
    public const string TEMPERATURE = 'synapse_temperature';

    /**
     * L'option d'un appel qui dit les proportions de l'image demandée, largeur puis hauteur :
     * « 16:9 », « 1:1 »… Un appel qui ne demande pas d'image part sans elle, et un modèle qui ne
     * sert pas ces proportions dessine dans ses proportions habituelles.
     */
    public const string IMAGE_RATIO = 'synapse_image_ratio';

    /**
     * L'option d'un appel qui dit la taille de l'image demandée : « 512 », « 1K », « 2K », « 4K » ou
     * « 8K ». Un modèle qui ne sert pas cette taille dessine à sa taille habituelle.
     */
    public const string IMAGE_SIZE = 'synapse_image_size';

    /** Ce que lit le modèle à la place d'un fichier que son fournisseur a refusé, ou qu'il ne sait pas lire. */
    private const string REFUSED_FILE = '[Le fichier « %s » était joint ici, mais il n\'a pas pu être lu. S\'il compte pour la réponse, le dire à la personne.]';

    /** Combien de temps l'appel qui réessaie un modèle mis de côté le garde pour lui seul. */
    private const string TRIAL_HOLD = 'PT2M';

    /** Le temps, en secondes, entre deux regards sur une demande d'arrêt pendant une pause. */
    private const float STOP_LOOK = 1.0;

    /** Les outils du fournisseur qui cherchent sur internet, sous leur nom chez Gemini et chez Claude. */
    private const array SEARCH_TOOLS = ['google_search', 'web_search'];

    public function __construct(
        private SettingsStore $settings,
        private ContainerInterface $platforms,
        private Ceilings $ceilings,
        private CallLog $log,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
        private string $safeguards = Safeguards::BLOCK,
        private ?Tracer $tracer = null,
        private ?Features $features = null,
        private ?FoundSources $found = null,
        private ?PrivateNames $privateNames = null,
        private ?ModelRests $rests = null,
        private ?ActingAccount $acting = null,
        private ThoughtBonds $thoughts = new ThoughtBonds(),
        private ?Origins $origins = null,
        private ?Brief $brief = null,
        private ?CallSlots $slots = null,
        private ?StopRequests $stops = null,
        private ?Protections $protections = null,
    ) {
    }

    /**
     * Envoie et attend la réponse entière.
     *
     * @param array<mixed>|string|object $input        ce qu'attend la plateforme : un sac de messages, le plus souvent
     * @param array<string, mixed>       $options      les réglages propres à cet appel, qui l'emportent sur ceux du rôle
     * @param list<Capability>           $capabilities ce que le fournisseur doit pouvoir faire lui-même
     *
     * @throws CeilingReached   quand un plafond est atteint ; cet appel n'est pas parti, un appel coupé avant lui est payé
     * @throws NoSettings       quand aucun réglage ne dit quel modèle tient le rôle ; l'appel n'est pas parti
     * @throws ModelUnavailable quand aucun modèle du rôle n'a pu servir l'appel
     * @throws NoAbleModel      quand aucun modèle permis ne sait faire ce dont l'usage a besoin ; l'appel n'est pas parti
     * @throws UnfinishedAnswer quand la réponse s'est arrêtée avant sa fin ; elle est payée, et rien n'en est rendu
     *
     * Un modèle qui ne sait pas faire ce qui est demandé lève {@see UnsupportedCapability}, avant
     * que l'appel parte
     */
    public function ask(Purpose $purpose, array|string|object $input, array $options = [], CallContext $context = new CallContext(), array $capabilities = []): ResultInterface
    {
        $context = $context->actingFor($this->acting);
        $options = ['stream' => false] + $options;
        $estimate = self::estimateOf($options);
        $capabilities = $this->features?->allowed($capabilities, $context->account) ?? $capabilities;
        $read = $this->readingOf($input, $options);
        $carried = Carried::by($input, $options);

        return $this->attempt($purpose, $context, function (OpenCall $call) use ($input, $options, $capabilities, $estimate): ResultInterface {
            [$deferred, $print] = $this->send($call, $input, $options, $capabilities);

            try {
                $result = $this->resultOf($deferred, $call->route, $options);
            } catch (UnfinishedAnswer $unfinished) {
                $this->close($call, Outcome::Unreadable, $this->usageOfUnreadable($deferred, $options), $unfinished, self::rawData($deferred));

                throw $unfinished->mayPassAgain() ? $unfinished : new ArrivedAnswer($unfinished);
            } catch (\Throwable $failure) {
                if (FailureReading::cutAfterSending($failure)) {
                    $this->closeCut($call, $failure, $estimate, $options);

                    throw $failure;
                }

                $call->draft->askedWait = AskedWait::of($failure, $deferred, $this->clock->now());
                $usage = $this->usageOfUnreadable($deferred, $options);
                $this->close($call, null === $usage ? Outcome::Failed : Outcome::Unreadable, $usage, $failure);

                throw null === $usage ? $failure : new ArrivedAnswer($failure);
            }

            $usage = $result->getMetadata()->get('token_usage');
            $call->draft->result = $result;
            $raw = self::rawData($deferred);

            if (null !== $print) {
                $this->thoughts->learn($print, Message::ofAssistant($result));
            }

            $this->close($call, Outcome::Answered, $usage instanceof TokenUsageInterface ? $usage : null, null, $raw);
            $result->getMetadata()->add(self::ANSWERED_BY, $call->route->model);
            $result->getMetadata()->add(self::SEARCHED, FamilyDialect::queries($call->route->family, $raw));
            $result->getMetadata()->add(self::FOUND, FamilyDialect::sources($call->route->family, $raw));

            return $result;
        }, $estimate, $read, $carried);
    }

    /**
     * Envoie et rend la réponse en flux. L'appel s'écrit au journal quand le flux se termine,
     * casse, ou cesse d'être lu. Un repli n'est essayé qu'avant le premier morceau.
     *
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     * @param list<Capability>           $capabilities
     *
     * @throws CeilingReached   quand un plafond est atteint ; cet appel n'est pas parti, un appel coupé avant lui est payé
     * @throws NoSettings       quand aucun réglage ne dit quel modèle tient le rôle ; l'appel n'est pas parti
     * @throws ModelUnavailable quand aucun modèle du rôle n'a pu servir l'appel
     * @throws NoAbleModel      quand aucun modèle permis ne sait faire ce dont l'usage a besoin ; l'appel n'est pas parti
     *
     * Un modèle qui ne sait pas faire ce qui est demandé lève {@see UnsupportedCapability}, avant
     * que l'appel parte
     */
    public function stream(Purpose $purpose, array|string|object $input, array $options = [], CallContext $context = new CallContext(), array $capabilities = []): StreamResult
    {
        $context = $context->actingFor($this->acting);
        $options = ['stream' => true] + $options;
        $estimate = self::estimateOf($options);
        $capabilities = $this->features?->allowed($capabilities, $context->account) ?? $capabilities;
        $read = $this->readingOf($input, $options);
        $carried = Carried::by($input, $options);

        return $this->attempt($purpose, $context, function (OpenCall $call) use ($input, $options, $capabilities, $estimate): StreamResult {
            [$deferred, $print] = $this->send($call, $input, $options, $capabilities);

            try {
                $result = $deferred->getResult();
            } catch (\Throwable $failure) {
                if (FailureReading::cutAfterSending($failure)) {
                    $this->closeCut($call, $failure, $estimate, $options);
                } else {
                    $call->draft->askedWait = AskedWait::of($failure, $deferred, $this->clock->now());
                    $this->close($call, Outcome::Failed, null, $failure);
                }

                throw $failure;
            }

            if (!$result instanceof StreamResult) {
                $this->close($call, Outcome::Unreadable, null, null);

                throw new ArrivedAnswer(new \LogicException(\sprintf('Le modèle « %s » n\'a pas répondu en flux.', $call->route->model)));
            }

            $raw = $deferred->getRawResult();
            $tally = $raw instanceof SearchTally ? $raw : null;

            $result->addListener(new TraceCollector($call->draft));

            if (Family::Claude === $call->route->family) {
                $result->addListener(new ClaudeStreamEnd($call->route->model, isset($options['response_format'])));
            }

            if (null !== $print) {
                $result->addListener(new ThoughtListener(function (AssistantMessage $answer) use ($print): void {
                    $this->thoughts->learn($print, $answer);
                }));
            }

            $result->addListener(new StreamRecorder(
                function (Outcome $outcome, ?TokenUsageInterface $usage, ?\Throwable $error, int $received) use ($call, $tally, $input): void {
                    $this->close($call, $outcome, $usage, $error, $tally?->searched(), Outcome::Interrupted === $outcome ? self::chargeOf($call, $usage, $input, $received, $tally?->searched()) : null);
                },
            ));

            return $result;
        }, $estimate, $read, $carried);
    }

    /**
     * Les empreintes de ces textes, dans l'ordre reçu : la suite de nombres qui dit le sens de
     * chacun, pour chercher par le sens.
     *
     * Le modèle est celui des réglages de la tâche — son propre modèle, sinon celui de son niveau,
     * « empreintes » pour une tâche qui le demande —, et seulement un modèle d'empreintes du
     * catalogue : un modèle qui n'en rend pas est sauté au profit de son modèle de secours. Au-delà
     * de ce que le fournisseur accepte en un appel, la porte découpe : chaque appel passe les
     * plafonds, s'écrit au journal et se paie, et tous sont faits par le modèle qui a servi le
     * premier, pour que les empreintes rendues ensemble se comparent. Les préfixes, titres et types
     * de tâche que demande un modèle sont l'affaire de sa plateforme.
     *
     * @param non-empty-list<string|EmbeddingText> $texts      un titre ne se donne qu'aux morceaux à ranger
     * @param ?int                                 $dimensions la longueur qu'attend l'application, positive : une autre est refusée
     *
     * @throws CeilingReached    quand un plafond est atteint ; cet appel n'est pas parti, ceux d'avant sont payés
     * @throws NoSettings        quand aucun réglage ne dit quel modèle sert la tâche ; rien n'est parti
     * @throws NoAbleModel       quand aucun modèle permis ne rend d'empreintes ; rien n'est parti
     * @throws ModelUnavailable  quand aucun modèle n'a pu servir l'appel
     * @throws EmbeddingMismatch quand le fournisseur n'a pas rendu une empreinte de la bonne longueur par texte
     */
    public function embed(Purpose $purpose, array $texts, EmbeddingTask $task = EmbeddingTask::Document, ?int $dimensions = null, CallContext $context = new CallContext()): EmbeddingResult
    {
        $context = $context->actingFor($this->acting);
        $items = self::embeddingTexts($texts, $task);

        if (null !== $dimensions && $dimensions < 1) {
            throw new \InvalidArgumentException('La longueur attendue d\'une empreinte est un nombre positif.');
        }

        $context = new CallContext($context->account, $context->subject, $context->run, $context->conversation, model: $context->model, rehearsal: $context->rehearsal, background: $context->background, stage: $context->stage, away: $context->away);
        $settings = $this->settings->current()?->settings() ?? throw NoSettings::yet();
        $routes = $this->embeddingRoutes($purpose, $settings, $context);
        $served = null;
        $vectors = [];
        $tokens = 0;
        $cost = null;
        $reference = null;
        $calls = 0;

        foreach (array_chunk($items, $this->batchOf($routes[0])) as $chunk) {
            $this->guard($purpose, $served ?? $routes[0], $settings, $context);

            /** @var array{0: ModelRoute, 1: array{vectors: list<list<float>>, tokens: int, cost: Money, reference: Money}} $done */
            $done = $this->across($purpose, null === $served ? $routes : [$served], $context, $settings, fn (OpenCall $call): array => [$call->route, $this->embedOn($call, $chunk, $task, $dimensions)]);
            [$served, $part] = $done;
            $vectors = [...$vectors, ...$part['vectors']];
            $tokens += $part['tokens'];
            $cost = null === $cost ? $part['cost'] : $cost->plus($part['cost']);
            $reference = null === $reference ? $part['reference'] : $reference->plus($part['reference']);
            ++$calls;
        }

        if ([] === $vectors) {
            throw new \LogicException('Aucune empreinte n\'a été rendue.');
        }

        return new EmbeddingResult($vectors, $served->model, $served->name, $tokens, $cost, $reference, $calls);
    }

    /**
     * Le modèle qui répondrait aujourd'hui à cet appel, avec sa réflexion, sans rien envoyer : celui
     * de l'usage, ou de l'étage que le contexte nomme, sans les modèles retirés ni ceux qui sortent
     * de la zone de l'usage, et remplacé comme à l'appel quand il ne sait pas faire ce dont l'usage
     * a besoin. Un repli ne se prévoit pas : c'est le premier modèle qui est rendu.
     *
     * @throws NoSettings
     * @throws NoAbleModel
     * @throws \InvalidArgumentException quand l'usage ne déclare pas l'étage nommé
     */
    public function routeFor(Purpose $purpose, CallContext $context = new CallContext()): ModelRoute
    {
        $context = $context->actingFor($this->acting);
        $settings = $this->settings->current()?->settings() ?? throw NoSettings::yet();
        $routes = $settings->routesFor($purpose, $this->clock->now(), $context->pace, $context->quick, $context->model, $context->stage);

        if ([] === $routes) {
            throw NoSettings::noRouteLeft((null === $context->stage ? null : $settings->startingPresetOf($purpose, $context->stage)) ?? $purpose->role(), $purpose, $settings->zoneFor($purpose));
        }

        return $this->ableRoutes($purpose, $routes, $settings, $context, quiet: true)[0];
    }

    /**
     * Si le modèle qui servirait l'appel ({@see self::routeFor()}) réfléchit avant toute réponse,
     * même au plus bas : sa réflexion se compte alors sous le plafond d'écriture de l'appel, qui
     * lui laisse de la place.
     *
     * @throws NoSettings
     * @throws NoAbleModel
     */
    public function alwaysThinks(Purpose $purpose, CallContext $context = new CallContext()): bool
    {
        return KnownModels::alwaysThinks($this->routeFor($purpose, $context)->model);
    }

    /**
     * Ce que coûterait aujourd'hui cette consommation sur le modèle qui servirait l'appel
     * ({@see self::routeFor()}), dans la monnaie des plafonds : de quoi estimer un appel avant de
     * le faire. Nul quand le modèle n'a pas encore de prix.
     *
     * @throws NoSettings
     * @throws NoAbleModel
     */
    public function estimate(Purpose $purpose, Usage $usage, CallContext $context = new CallContext()): ?Money
    {
        $settings = $this->settings->current()?->settings() ?? throw NoSettings::yet();
        $price = $this->routeFor($purpose, $context)->tariff->at($this->clock->now());

        return null === $price ? null : $settings->exchange->toReference($price->cost($usage));
    }

    /**
     * Essaie un modèle, sans plafond ni repli, par une question d'un mot. L'essai se paie, et
     * s'écrit au journal sous l'usage « synapse:doctor ».
     *
     * @return ?string nul quand le modèle a répondu ; sinon, ce qui l'en a empêché
     *
     * @throws NoSettings
     */
    public function probe(string $model): ?string
    {
        $settings = $this->settings->current()?->settings() ?? throw NoSettings::yet();
        $route = $settings->model($model) ?? throw new \InvalidArgumentException(\sprintf('Aucun modèle « %s » n\'est déclaré dans les réglages.', $model));
        $call = $this->callOn(Probing::Doctor, $route, $settings, new CallContext());

        $kind = KnownModels::find($route->model)?->kind;

        if (KnownModel::EMBEDDING === $kind) {
            try {
                $this->embedOn($call, [new EmbeddingText('ok')], EmbeddingTask::Query, null);
            } catch (\Throwable $failure) {
                return self::reasonOf($failure instanceof ArrivedAnswer ? $failure->getPrevious() ?? $failure : $failure);
            }

            return null;
        }

        try {
            [$deferred] = $this->send($call, new MessageBag(Message::ofUser(KnownModel::VOICE === $kind ? 'Bonjour.' : 'Réponds seulement : ok')), ['stream' => false], KnownModel::VOICE === $kind ? [Capability::SpeechOutput] : []);
            $result = $deferred->getResult();
        } catch (\Throwable $failure) {
            if (!isset($deferred)) {
                return self::reasonOf($failure);
            }

            $this->close($call, Outcome::Failed, null, $failure);

            return self::reasonOf($failure);
        }

        $usage = $result->getMetadata()->get('token_usage');
        $this->close($call, Outcome::Answered, $usage instanceof TokenUsageInterface ? $usage : null, null, self::rawData($deferred));

        return null;
    }

    /**
     * Fait l'appel sur chaque modèle que l'usage peut essayer, jusqu'au premier qui le sert.
     *
     * @template T
     *
     * @param \Closure(OpenCall): T $call
     *
     * @return T
     *
     * @throws NoSettings
     * @throws CeilingReached
     * @throws ModelUnavailable
     * @throws NoAbleModel
     */
    private function attempt(Purpose $purpose, CallContext $context, \Closure $call, float|Money|null $estimate = null, ?BriefReading $read = null, Carried $carried = new Carried()): mixed
    {
        $settings = $this->settings->current()?->settings() ?? throw NoSettings::yet();
        $first = $settings->routeFor($purpose, $context->stage) ?? throw NoSettings::forRole($settings->startingPresetOf($purpose, $context->stage) ?? $purpose->role(), $purpose);
        $routes = $settings->routesFor($purpose, $this->clock->now(), $context->pace, $context->quick, $context->model, $context->stage);

        $this->guard($purpose, $routes[0] ?? $first, $settings, $context, $estimate, $read);

        if ([] === $routes) {
            throw NoSettings::noRouteLeft((null === $context->stage ? null : $settings->startingPresetOf($purpose, $context->stage)) ?? (null === $context->pace ? null : $settings->pace($context->pace)?->role) ?? $purpose->role(), $purpose, $settings->zoneFor($purpose));
        }

        return $this->across($purpose, $this->ableRoutes($purpose, $routes, $settings, $context, $this->neededFor($purpose, $routes, $settings, $context, $carried)), $context, $settings, $call, $read, $carried, $estimate);
    }

    /**
     * Ce que l'envoi demande au modèle de savoir faire : ce que porte le dernier message, et ce que
     * demandent les fichiers anciens tant qu'un modèle sait tout prendre à la fois. Un fichier ancien
     * que personne ne sait lire ne demande rien : l'appel part sans lui.
     *
     * @param non-empty-list<ModelRoute> $routes
     *
     * @return list<string>
     */
    private function neededFor(Purpose $purpose, array $routes, Settings $settings, CallContext $context, Carried $carried): array
    {
        $needs = $carried->needs;

        foreach ($carried->wished as $wish) {
            try {
                $this->ableRoutes($purpose, $routes, $settings, $context, [...$needs, $wish], true);
                $needs[] = $wish;
            } catch (NoAbleModel) {
            }
        }

        return $needs;
    }

    /**
     * Vérifie les plafonds avant qu'un appel parte ; un refus s'écrit au journal, sur ce modèle.
     *
     * @throws CeilingReached
     */
    private function guard(Purpose $purpose, ModelRoute $route, Settings $settings, CallContext $context, float|Money|null $estimate = null, ?BriefReading $read = null): void
    {
        try {
            $this->ceilings->check($settings, $purpose, $context->account, Ceilings::moneyOf($estimate, $settings), $context->stage);
        } catch (CeilingReached $refusal) {
            $this->close($this->callOn($purpose, $route, $settings, $context, $read), Outcome::Refused, null, $refusal);

            throw $refusal;
        }
    }

    /**
     * Fait l'appel sur chacun de ces modèles, dans l'ordre, jusqu'au premier qui le sert.
     *
     * @template T
     *
     * Un fournisseur peut refuser ce que le catalogue disait son modèle capable de prendre. Le modèle
     * suivant est alors essayé ; après le dernier, la demande repart une fois, sans ses fichiers, vers
     * le premier qui l'a refusée, et le modèle lit à leur place qu'ils manquent.
     *
     * @param non-empty-list<ModelRoute> $routes
     * @param \Closure(OpenCall): T      $call
     *
     * @return T
     *
     * @throws ModelUnavailable
     */
    private function across(Purpose $purpose, array $routes, CallContext $context, Settings $settings, \Closure $call, ?BriefReading $read = null, Carried $carried = new Carried(), float|Money|null $estimate = null): mixed
    {
        $attempts = [];
        $routes = $this->awake($purpose, $routes);

        $refused = [];
        $retried = false;
        $bareFrom = null;
        $quota = $context->quick ? null : $settings->quotaRetryFor($purpose);
        $waits = null === $quota ? null : new QuotaWaits($quota, !$context->background);
        $waiting = null;

        for ($index = 0; $index < \count($routes); ++$index) {
            $route = $routes[$index];

            if (isset($refused[$route->platform])) {
                continue;
            }

            $waits?->on($index);
            $open = $this->callOn($purpose, $route, $settings, $context, $read, null !== $bareFrom && $index >= $bareFrom, $waits);

            if (null !== $waiting) {
                $this->slots?->pass($waiting, $open);
                $waiting = null;
            }

            try {
                $result = $this->inSlot($open, $settings, $call);
                $this->recovered($route);

                return $result;
            } catch (ArrivedAnswer $arrived) {
                throw $arrived->getPrevious() ?? $arrived;
            } catch (UnfinishedAnswer $unfinished) {
                $left = array_filter(\array_slice($routes, $index + 1), static fn (ModelRoute $next): bool => !isset($refused[$next->platform]));

                if ($retried && [] === $left) {
                    throw $unfinished;
                }

                $this->logger->warning($retried
                    ? 'Le modèle {model} n\'a pas tenu la forme imposée pour l\'usage {purpose} : le repli suivant est essayé.'
                    : 'Le modèle {model} n\'a pas tenu la forme imposée pour l\'usage {purpose} : l\'appel est refait une fois.', ['model' => $route->model, 'purpose' => $purpose->value]);

                // La réponse perdue est payée : les plafonds la comptent avant l'essai suivant.
                $this->guard($purpose, $route, $settings, $context);

                if (!$retried) {
                    $retried = true;
                    --$index;
                }
            } catch (\Throwable $failure) {
                $reason = FailureReading::of($failure);

                if (null === $reason && $carried->reaches($route->model) && (null === $bareFrom || $index < $bareFrom) && FailureReading::refusesRequest($failure)) {
                    if (null === $bareFrom && $carried->filesReach($route->model)) {
                        $bareFrom = \count($routes);
                        $routes[] = $route;
                    }

                    if ([] !== array_filter(\array_slice($routes, $index + 1), static fn (ModelRoute $next): bool => !isset($refused[$next->platform]))) {
                        $this->logger->warning('Le modèle {model} a refusé la demande de l\'usage {purpose}, qui porte des fichiers ou des outils : elle essaie le modèle suivant, puis repart sans ses fichiers.', [
                            'model' => $route->model,
                            'purpose' => $purpose->value,
                        ]);

                        continue;
                    }
                }

                if (null === $reason) {
                    throw $failure;
                }

                $pause = $waits?->next;

                if (null !== $pause) {
                    $this->logger->info('Le quota du modèle {model} est atteint pour l\'usage {purpose} : il est redemandé dans {seconds} s.', [
                        'model' => $route->model,
                        'purpose' => $purpose->value,
                        'seconds' => $pause,
                    ]);

                    try {
                        $this->waitBefore($pause, $open, $settings);
                        // D'autres appels ont pu dépenser pendant la pause.
                        $this->guard($purpose, $route, $settings, $context, $estimate, $read);
                    } catch (\Throwable $given) {
                        $this->slots?->release($open);
                        $this->failedOn($route, $reason, $settings);

                        throw $given;
                    }

                    $waiting = $open;
                    --$index;

                    continue;
                }

                $attempts[] = ['model' => $route->model, 'region' => $route->region, 'failure' => $reason];

                // Sans clé, rien n'est parti : le modèle sert dès qu'elle est donnée.
                if (!$failure instanceof MissingProviderKey) {
                    $this->failedOn($route, $reason, $settings);
                }

                if (ProviderFailure::Denied === $reason) {
                    $refused[$route->platform] = true;
                }

                $left = array_filter(\array_slice($routes, $index + 1), static fn (ModelRoute $next): bool => !isset($refused[$next->platform]));

                if ((!$reason->triesNext() && ProviderFailure::Denied !== $reason) || [] === $left) {
                    throw ModelUnavailable::after($attempts, $failure);
                }

                // Un appel coupé après son départ est compté : les plafonds le voient avant le repli.
                if (FailureReading::cutAfterSending($failure)) {
                    $this->guard($purpose, $left[array_key_first($left)], $settings, $context, $estimate, $read);
                }

                $this->logger->warning(ProviderFailure::Denied === $reason
                    ? 'Le fournisseur refuse l\'accès au modèle {model} pour l\'usage {purpose} ({reason}) : les replis de la même plateforme sont sautés, le premier d\'une autre est essayé.'
                    : 'Le modèle {model} n\'a pas pu servir l\'usage {purpose} ({reason}) : le repli suivant est essayé.', [
                        'model' => $route->model,
                        'purpose' => $purpose->value,
                        'reason' => $reason->value,
                    ]);
            }
        }

        throw new \LogicException('Aucun modèle n\'a été essayé.');
    }

    /**
     * Attend avant de redemander le même modèle, tant que la personne n'arrête pas sa réponse.
     *
     * @throws StopAsked
     */
    private function waitBefore(float $seconds, OpenCall $open, Settings $settings): void
    {
        $conversation = $open->context->conversation;
        $watched = true === $this->stops?->watches($conversation);

        while (true !== $this->stops?->asked($conversation)) {
            if ($seconds <= 0.0) {
                return;
            }

            $slice = $watched ? min(self::STOP_LOOK, $seconds) : $seconds;
            $this->pause($slice);
            $seconds -= $slice;
        }

        $this->close($this->callOn($open->purpose, $open->route, $settings, $open->context, $open->brief), Outcome::Interrupted, null, null);

        throw new StopAsked();
    }

    private function pause(float $seconds): void
    {
        if ($this->clock instanceof SleepingClock) {
            $this->clock->sleep($seconds);

            return;
        }

        usleep((int) ceil($seconds * 1_000_000));
    }

    /**
     * Fait l'appel dans une des places de la personne quand un plafond la concerne : le journal ne
     * connaît une dépense qu'une fois l'appel fini, et trop d'appels à la fois les passeraient tous.
     *
     * @template T
     *
     * @param \Closure(OpenCall): T $call
     *
     * @return T
     *
     * @throws CeilingReached
     */
    private function inSlot(OpenCall $open, Settings $settings, \Closure $call): mixed
    {
        $bounded = null !== $settings->daily || null !== $settings->ceilingFor($open->purpose) || null !== $settings->personHourlyCalls() || null !== $settings->accountDaily() || null !== $settings->accountMonthly() || null !== $settings->accountCeilingFor($open->purpose);

        if ($bounded && false === $this->slots?->take($open)) {
            $refusal = CeilingReached::atOnce(CallSlots::PER_PERSON);
            $this->close($open, Outcome::Refused, null, $refusal);

            throw $refusal;
        }

        try {
            return $call($open);
        } catch (\Throwable $failure) {
            if (null === $open->waits?->next) {
                $this->slots?->release($open);
            }

            throw $failure;
        }
    }

    /**
     * Les modèles de la liste qui ne sont pas mis de côté, dans l'ordre. Un modèle dont la pause est
     * finie n'y reste que pour l'appel qui obtient de le réessayer. Quand tous sont de côté, la liste
     * entière revient : mieux vaut un essai de plus que pas d'appel du tout.
     *
     * @param non-empty-list<ModelRoute> $routes
     *
     * @return non-empty-list<ModelRoute>
     */
    private function awake(Purpose $purpose, array $routes): array
    {
        if (null === $this->rests) {
            return $routes;
        }

        try {
            $rests = $this->rests->all();
        } catch (\Throwable $failure) {
            $this->logger->warning('Les modèles mis de côté n\'ont pas pu être lus ({error}) : tous sont essayés.', ['error' => $failure->getMessage()]);

            return $routes;
        }

        $now = $this->clock->now();
        $awake = [];

        foreach ($routes as $route) {
            $rest = $rests[self::restName($route)] ?? null;

            if (null === $rest || null === $rest->until) {
                $awake[] = $route;
            } elseif (!$rest->restsAt($now) && $this->rests->claimTrial(self::restName($route), $now, $now->add(new \DateInterval(self::TRIAL_HOLD)))) {
                $awake[] = $route;
            } else {
                $this->logger->info('Le modèle {model} est mis de côté après {failures} échecs de suite : il est sauté pour l\'usage {purpose}.', [
                    'model' => $route->model,
                    'failures' => $rest->failures,
                    'purpose' => $purpose->value,
                ]);
            }
        }

        return [] === $awake ? $routes : $awake;
    }

    private function recovered(ModelRoute $route): void
    {
        try {
            $this->rests?->succeeded(self::restName($route));
        } catch (\Throwable $failure) {
            $this->logger->warning('La réussite du modèle {model} n\'a pas pu effacer ses échecs ({error}).', ['model' => $route->model, 'error' => $failure->getMessage()]);
        }
    }

    private function failedOn(ModelRoute $route, ProviderFailure $reason, Settings $settings): void
    {
        try {
            $this->rests?->failed(self::restName($route), $reason, $this->clock->now(), $settings->setAsideFor(...));
        } catch (\Throwable $failure) {
            $this->logger->warning('L\'échec du modèle {model} n\'a pas pu être compté ({error}).', ['model' => $route->model, 'error' => $failure->getMessage()]);
        }
    }

    private static function restName(ModelRoute $route): string
    {
        return '' === $route->name ? $route->model : $route->name;
    }

    /**
     * Les modèles que les réglages donnent à la tâche pour des empreintes, dans l'ordre, sans ceux
     * qui ne sont pas des modèles d'empreintes du catalogue.
     *
     * @return non-empty-list<ModelRoute>
     *
     * @throws NoSettings
     * @throws NoAbleModel
     */
    private function embeddingRoutes(Purpose $purpose, Settings $settings, CallContext $context): array
    {
        $routes = $settings->routesFor($purpose, $this->clock->now(), model: $context->model, stage: $context->stage);

        if ([] === $routes) {
            $level = (null === $context->stage ? null : $settings->startingPresetOf($purpose, $context->stage)) ?? $purpose->role();

            throw null === $settings->routeFor($purpose, $context->stage) ? NoSettings::forRole($level, $purpose) : NoSettings::noRouteLeft($level, $purpose, $settings->zoneFor($purpose));
        }

        $able = array_values(array_filter($routes, static fn (ModelRoute $route): bool => KnownModel::EMBEDDING === KnownModels::find($route->model)?->kind));

        if ([] === $able) {
            throw NoAbleModel::forEmbeddings($purpose, $routes[0]->name);
        }

        if ($able[0] !== $routes[0]) {
            $this->logger->warning('Le modèle {model} ne rend pas d\'empreintes : {replacement} sert l\'usage {purpose} à sa place.', [
                'model' => $routes[0]->model,
                'purpose' => $purpose->value,
                'replacement' => $able[0]->model,
            ]);
        }

        return $able;
    }

    /**
     * @return positive-int
     */
    private function batchOf(ModelRoute $route): int
    {
        $platform = $this->platforms->has($route->platform) ? $this->platforms->get($route->platform) : null;

        return $platform instanceof BatchesEmbeddings ? max(1, $platform->embeddingBatch($route->model)) : self::EMBEDDING_BATCH;
    }

    /**
     * Un appel d'empreintes à un modèle, écrit au journal quelle que soit son issue.
     *
     * @param non-empty-list<EmbeddingText> $texts
     *
     * @return array{vectors: list<list<float>>, tokens: int, cost: Money, reference: Money}
     */
    private function embedOn(OpenCall $call, array $texts, EmbeddingTask $task, ?int $dimensions): array
    {
        $route = $call->route;
        $native = KnownModels::find($route->model)?->dimensions;

        if (null !== $dimensions && null !== $native && $dimensions > $native) {
            throw new \InvalidArgumentException(\sprintf('Le modèle « %s » rend des empreintes d\'au plus %d nombres : %d sont demandés.', $route->model, $native, $dimensions));
        }

        $input = array_map(static fn (EmbeddingText $text): string => $text->text, $texts);
        $options = [self::EMBEDDING_TASK => $task->value, self::EMBEDDING_TITLES => array_map(static fn (EmbeddingText $text): ?string => $text->title, $texts)];

        if (null !== $dimensions && $dimensions !== $native) {
            $options[self::EMBEDDING_DIMENSIONS] = $dimensions;
        }

        try {
            $platform = $this->platformOf($route);
            $this->tracer?->begin($call->draft, $input, $options);
            $deferred = $platform->invoke($route->model, $input, $options);
        } catch (\Throwable $failure) {
            if (FailureReading::cutAfterSending($failure)) {
                $this->closeCutEmbedding($call, $failure, $input);

                throw $failure;
            }

            $this->close($call, Outcome::Failed, null, $failure);

            throw $failure;
        }

        try {
            $result = $deferred->getResult();
        } catch (\Throwable $failure) {
            if (FailureReading::cutAfterSending($failure)) {
                $this->closeCutEmbedding($call, $failure, $input);

                throw $failure;
            }

            $call->draft->askedWait = AskedWait::of($failure, $deferred, $this->clock->now());
            $usage = $this->usageOfUnreadable($deferred, $options);
            $this->close($call, null === $usage ? Outcome::Failed : Outcome::Unreadable, $usage, $failure);

            throw null === $usage ? $failure : new ArrivedAnswer($failure);
        }

        $reported = $result->getMetadata()->get('token_usage');
        $usage = $reported instanceof TokenUsageInterface && ($reported->getPromptTokens() ?? 0) > 0
            ? $reported
            : new TokenUsage(promptTokens: self::tokensIn($input));
        $vectors = $result instanceof VectorResult ? array_values(array_map(static fn ($vector): array => array_map(floatval(...), $vector->getData()), $result->getContent())) : [];
        $mismatch = match (true) {
            \count($vectors) !== \count($input) => EmbeddingMismatch::count($route->model, \count($input), \count($vectors)),
            default => self::lengthMismatch($route->model, $vectors, $dimensions ?? $native),
        };

        if (null !== $mismatch) {
            $this->close($call, Outcome::Unreadable, $usage, $mismatch);

            throw new ArrivedAnswer($mismatch);
        }

        [$cost, $reference] = $this->close($call, Outcome::Answered, $usage, null);

        return ['vectors' => $vectors, 'tokens' => $usage->getPromptTokens() ?? 0, 'cost' => $cost, 'reference' => $reference];
    }

    /**
     * Un appel d'empreintes parti puis coupé a pu être facturé : il s'écrit au journal comme
     * interrompu, au prix du texte envoyé, pour que les plafonds le voient.
     *
     * @param list<string> $texts
     */
    private function closeCutEmbedding(OpenCall $call, \Throwable $failure, array $texts): void
    {
        $charged = $call->route->tariff->at($call->startedAt)?->cost(new Usage(input: self::tokensIn($texts)));

        $this->close($call, Outcome::Interrupted, null, $failure, null, $charged);
    }

    /**
     * Les tokens de ces textes quand le fournisseur ne les dit pas : un pour quatre caractères.
     *
     * @param list<string> $texts
     */
    private static function tokensIn(array $texts): int
    {
        return intdiv(array_sum(array_map(mb_strlen(...), $texts)), 4) + 1;
    }

    /**
     * @param list<list<float>> $vectors
     */
    private static function lengthMismatch(string $model, array $vectors, ?int $expected): ?EmbeddingMismatch
    {
        $expected ??= \count($vectors[0] ?? []);

        foreach ($vectors as $vector) {
            if (\count($vector) !== $expected || 0 === $expected) {
                return EmbeddingMismatch::length($model, $expected, \count($vector));
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $texts
     *
     * @return non-empty-list<EmbeddingText>
     */
    private static function embeddingTexts(array $texts, EmbeddingTask $task): array
    {
        $items = [];

        foreach ($texts as $text) {
            $item = match (true) {
                $text instanceof EmbeddingText => $text,
                \is_string($text) => new EmbeddingText($text),
                default => throw new \InvalidArgumentException('Une empreinte se demande pour un texte, ou un EmbeddingText.'),
            };

            if (EmbeddingTask::Query === $task && null !== $item->title) {
                throw new \InvalidArgumentException('Une recherche n\'a pas de titre : seuls les morceaux à ranger en portent un.');
            }

            $items[] = $item;
        }

        return [] === $items ? throw new \InvalidArgumentException('Il faut au moins un texte pour demander des empreintes.') : $items;
    }

    /**
     * Les modèles de l'appel qui savent faire ce dont l'usage et son envoi ont besoin, dans leur ordre ; sans
     * aucun, le premier modèle des réglages qui sait, produit la même chose, n'est pas retiré et sert
     * dans la zone de l'usage, avec la réflexion du modèle qu'il remplace.
     *
     * @param non-empty-list<ModelRoute> $routes
     * @param list<string>               $carried ce que l'envoi demande au modèle de savoir faire
     *
     * @return non-empty-list<ModelRoute>
     *
     * @throws NoAbleModel
     */
    private function ableRoutes(Purpose $purpose, array $routes, Settings $settings, CallContext $context, array $carried = [], bool $quiet = false): array
    {
        $needs = array_values(array_unique([...$purpose instanceof NeedsAbilities ? $purpose->needs() : [], ...$carried]));

        if ([] === $needs) {
            return $routes;
        }

        $able = array_values(array_filter($routes, static fn (ModelRoute $route): bool => KnownModels::mayDo($route->model, $needs)));
        $labels = array_map(static fn (string $need): string => KnownModel::ABILITIES[$need] ?? $need, $needs);

        if (null !== $context->model) {
            return [] === $able ? throw NoAbleModel::forcedModel($purpose, $context->model, $labels) : $able;
        }

        if ([] === $able) {
            $able = [$this->ableElsewhere($purpose, $routes, $settings, $needs) ?? throw NoAbleModel::forPurpose($purpose, $labels)];
        }

        if ($able[0] !== $routes[0] && !$quiet) {
            $this->logger->warning('Le modèle {model} ne sait pas faire ce que demande l\'usage {purpose} ({needs}) : {replacement} répond à sa place.', [
                'model' => $routes[0]->model,
                'purpose' => $purpose->value,
                'needs' => implode(', ', $labels),
                'replacement' => $able[0]->model,
            ]);
        }

        return $able;
    }

    /**
     * @param non-empty-list<ModelRoute> $routes
     * @param non-empty-list<string>     $needs
     */
    private function ableElsewhere(Purpose $purpose, array $routes, Settings $settings, array $needs): ?ModelRoute
    {
        $kind = match ($purpose->role()) {
            Role::Image => KnownModel::IMAGE,
            Role::Voice => KnownModel::VOICE,
            Role::Embedding => KnownModel::EMBEDDING,
            default => KnownModel::TEXT,
        };
        $tried = array_map(static fn (ModelRoute $route): string => $route->name, $routes);
        $zone = $settings->zoneFor($purpose);
        $today = $this->clock->now();
        /** @var array<string, mixed> $models */
        $models = $settings->document['models'] ?? [];

        foreach (array_keys($models) as $name) {
            $route = \in_array((string) $name, $tried, true) ? null : $settings->model((string) $name);
            $known = null === $route ? null : KnownModels::find($route->model);

            if (null === $route || null === $known || $known->kind !== $kind || [] !== array_diff($needs, $known->abilities)
                || $route->isRetiredAt($today) || !$zone->allows($route->region)) {
                continue;
            }

            return null === $routes[0]->thinking ? $route : $route->thinking($routes[0]->thinking);
        }

        return null;
    }

    private function callOn(Purpose $purpose, ModelRoute $route, Settings $settings, CallContext $context, ?BriefReading $read = null, bool $bare = false, ?QuotaWaits $waits = null): OpenCall
    {
        $role = match (true) {
            $context->quick => $settings->quickFor($purpose, $context->pace),
            null !== $context->stage => $settings->startingPresetOf($purpose, $context->stage),
            default => null === $context->pace ? null : $settings->pace($context->pace)?->role,
        };

        return new OpenCall($purpose, $route, $settings->exchange, $context, $this->clock->now(), hrtime(true), role: $role, searches: $settings->searchesFor($purpose), origin: $this->origins?->current(), brief: $read, bare: $bare, waits: $waits);
    }

    /**
     * Ce que l'appel donne à lire, morceau par morceau, quand l'application nomme ses morceaux. Ce
     * qu'un outil a rendu se nomme d'après les outils que l'appel offre ({@see LoggedTool}).
     *
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     */
    private function readingOf(array|string|object $input, array $options): ?BriefReading
    {
        if (null === $this->brief) {
            return null;
        }

        $tools = \is_array($options['tools'] ?? null) ? array_values(array_map(static fn (Tool $tool): string => $tool->getName(), array_filter($options['tools'], static fn (mixed $tool): bool => $tool instanceof Tool))) : null;
        $read = new BriefReader($this->brief)->read($input, $tools);

        return null === $read || $read->isEmpty() ? null : $read;
    }

    private static function reasonOf(\Throwable $failure): string
    {
        $reason = FailureReading::of($failure);
        $detail = mb_substr(trim(preg_replace('/\s+/', ' ', SecretMask::hideInFailure($failure->getMessage())) ?? ''), 0, 240);

        return (null === $reason ? new \ReflectionClass($failure)->getShortName() : $reason->describe()).('' === $detail ? '' : ' — '.$detail);
    }

    /**
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     * @param list<Capability>           $capabilities
     *
     * @return array{DeferredResult, ?string} la réponse à venir, et l'empreinte de ce qui est parti quand elle sert à garder ses réflexions
     */
    private function send(OpenCall $call, array|string|object $input, array $options, array $capabilities): array
    {
        $route = $call->route;
        $estimate = self::estimateOf($options);
        unset($options[self::ESTIMATE]);

        // La recherche sur internet aide une réponse sans la conditionner : un modèle qui ne sait
        // pas chercher répond sans, et le journal de l'application le dit.
        if (\in_array(Capability::WebSearch, $capabilities, true) && !FamilyDialect::supports($route->family, Capability::WebSearch)) {
            $capabilities = array_values(array_filter($capabilities, static fn (Capability $capability): bool => Capability::WebSearch !== $capability));
            $this->logger->warning('Le modèle {model} ne sait pas chercher sur internet : l\'usage {purpose} reçoit une réponse sans recherche.', ['model' => $route->model, 'purpose' => $call->purpose->value]);
        }

        $options = FamilyDialect::canonicalOptions($options);
        $bound = \in_array(Capability::WebSearch, $capabilities, true) ? $this->searchBound($call, $options[self::MAX_SEARCHES] ?? null) : null;
        unset($options[self::MAX_SEARCHES]);

        if (0 === $bound) {
            $capabilities = array_values(array_filter($capabilities, static fn (Capability $capability): bool => Capability::WebSearch !== $capability));
            $this->logger->warning('L\'usage {purpose} a fait toutes les recherches sur internet que permet une réponse : il répond sans chercher.', ['purpose' => $call->purpose->value]);
        } elseif (null !== $bound) {
            $options[self::MAX_SEARCHES] = $bound;
        }

        try {
            $settings = array_replace_recursive(
                FamilyDialect::defaultOptions($route->family),
                null === $route->thinking ? [] : FamilyDialect::thinkingOptions($route->family, KnownModels::closestThinking($route->model, $route->thinking), KnownModels::find($route->model)?->thinking),
                FamilyDialect::capabilityOptions($route->family, $route->model, $capabilities, $route->voice),
            );

            $platform = $this->platformOf($route);
            $prepared = $this->prepared($input instanceof MessageBag ? self::withoutFiles($input, $call->bare ? null : $route->model) : $input, $route->family, \in_array(Capability::SpeechOutput, $capabilities, true));
            $final = FamilyDialect::withCommonOptions($route->family, $route->model, FamilyDialect::withThinkingBudgetUnderCeiling(self::withCache($route->family, self::withoutMoreTools($route->family, self::withSearchBound($route->family, $this->withoutPrivateSearch($call, $input, array_replace_recursive($settings, $options)))))));
            $print = null;

            if (Family::Claude === $route->family) {
                if (\is_array($final['response_format']['json_schema']['schema'] ?? null)) {
                    $final['response_format']['json_schema']['schema'] = ClaudeSchema::clean($final['response_format']['json_schema']['schema']);
                }

                // Un modèle qui réfléchit dans un budget veut relire ses réflexions, et ne les lie à rien.
                if ($prepared instanceof MessageBag && KnownModel::THINKING_BUDGET !== KnownModels::find($route->model)?->thinking) {
                    [$prepared, $print] = $this->thoughts->untie($prepared, $final);
                }
            }

            $call->draft->offered = self::toolNames($final);
            $this->tracer?->begin($call->draft, $prepared, $final);

            return [$platform->invoke($route->model, $prepared, $final), $print];
        } catch (\Throwable $failure) {
            if (FailureReading::cutAfterSending($failure)) {
                $this->closeCut($call, $failure, $estimate, $options);
            } else {
                $this->close($call, Outcome::Failed, null, $failure);
            }

            throw $failure;
        }
    }

    /**
     * La réponse entière, lue seulement si elle est allée au bout.
     *
     * @param array<string, mixed> $options
     *
     * @throws UnfinishedAnswer
     */
    private function resultOf(DeferredResult $deferred, ModelRoute $route, array $options): ResultInterface
    {
        if (Family::Claude !== $route->family) {
            return $deferred->getResult();
        }

        $failure = null;

        try {
            $result = $deferred->getResult();
        } catch (\Throwable $failure) {
            if (FailureReading::cutAfterSending($failure)) {
                throw $failure;
            }

            $result = null;
        }

        $raw = self::rawData($deferred);
        $formatted = isset($options['response_format']);
        $cut = ClaudeAnswer::cut($raw, $formatted);

        if (null !== $cut) {
            throw new UnfinishedAnswer($route->model, $cut);
        }

        if ($formatted && null !== $last = ClaudeAnswer::onLastText($deferred, $raw, $options)) {
            return $last->getResult();
        }

        return $result ?? throw $failure;
    }

    /**
     * Combien de recherches l'appel peut encore faire : la borne de l'usage dans les réglages vaut
     * pour toute la réponse — ce que ses appels du même usage ont déjà cherché s'en retire —, et
     * l'appel peut en demander moins, jamais plus. Nulle quand rien ne borne l'appel.
     */
    private function searchBound(OpenCall $call, mixed $asked): ?int
    {
        $asked = \is_int($asked) && $asked > 0 ? $asked : null;

        if (null === $call->searches) {
            return $asked;
        }

        $used = 0;

        if (null !== $call->context->run) {
            foreach ($this->log->search(new CallQuery(purpose: (string) $call->purpose->value, run: $call->context->run), 500) as $record) {
                $used += $record->searches;
            }
        }

        $left = max(0, $call->searches - $used);

        return null === $asked ? $left : min($asked, $left);
    }

    /**
     * Les réglages d'un appel qui peut chercher sur internet, sans la recherche quand ce qu'il porte
     * n'est pas fait que de mots publics ({@see PublicText}) : le fournisseur écrit sa recherche
     * d'après tout ce qu'il reçoit, après le dernier passage par la porte. L'appel part sans
     * chercher, et le journal de l'application le dit. Quand les réglages laissent les mots privés
     * dans une recherche ({@see Protection::PrivateSearch}), seuls un secret, un courriel, un lien,
     * un téléphone ou ce qui ne se lit pas la retirent.
     *
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $final
     *
     * @return array<string, mixed>
     */
    private function withoutPrivateSearch(OpenCall $call, array|string|object $input, array $final): array
    {
        $tools = \is_array($final['server_tools'] ?? null) ? $final['server_tools'] : [];
        $searches = array_intersect_key($tools, array_flip(self::SEARCH_TOOLS));

        if ([] === array_filter($searches)) {
            return $final;
        }

        $text = self::textOf($input);

        $publicOnly = $this->protections?->active(Protection::PrivateSearch) ?? true;

        if (null !== $text && ($publicOnly ? PublicText::allows($text, $this->privateNames?->of($call->context) ?? []) : PublicText::allowsPrivateWords($text))) {
            return $final;
        }

        $tools = array_diff_key($tools, $searches);

        if ([] === $tools) {
            unset($final['server_tools']);
        } else {
            $final['server_tools'] = $tools;
        }

        $this->logger->warning('L\'usage {purpose} part sans chercher sur internet : ce que porte l\'appel '.($publicOnly ? 'n\'est pas fait que de mots publics.' : 'contient un secret, un courriel, un lien, un numéro de téléphone ou un fichier.'), ['purpose' => $call->purpose->value]);

        return $final;
    }

    /**
     * @param array<string, mixed> $final
     *
     * @return array<string, mixed>
     */
    private static function withSearchBound(Family $family, array $final): array
    {
        $max = $final[self::MAX_SEARCHES] ?? null;
        unset($final[self::MAX_SEARCHES]);

        if (\is_int($max) && $max > 0 && Family::Claude === $family && true === ($final['server_tools']['web_search'] ?? null)) {
            $final['server_tools']['web_search'] = ['max_uses' => $max];
        }

        return $final;
    }

    /**
     * @param array<string, mixed> $final
     *
     * @return array<string, mixed>
     */
    private static function withoutMoreTools(Family $family, array $final): array
    {
        $none = true === ($final[self::NO_MORE_TOOLS] ?? null);
        unset($final[self::NO_MORE_TOOLS]);

        return $none ? array_replace($final, FamilyDialect::noToolOptions($family)) : $final;
    }

    /**
     * Le début d'un appel à Claude gardé en cache quand il se relira ({@see self::CACHED}) : la
     * marque se pose sur le dernier bloc envoyé, et avance d'elle-même d'un appel au suivant.
     *
     * @param array<string, mixed> $final
     *
     * @return array<string, mixed>
     */
    private static function withCache(Family $family, array $final): array
    {
        $cached = $final[self::CACHED] ?? (\is_array($final['tools'] ?? null) && [] !== $final['tools']);
        unset($final[self::CACHED]);

        return Family::Claude === $family && true === $cached ? [...$final, 'cache_control' => ['type' => 'ephemeral']] : $final;
    }

    /**
     * Tout le texte d'une entrée, consigne comprise et protections exceptées — sauf la consigne de
     * recherche que le paquet écrit lui-même ({@see ResearchFinding::INSTRUCTION}), dont seul ce
     * qui la suit est jugé —, ou nul quand elle porte
     * autre chose que du texte (une image, un document, un son) : ce qui ne se lit pas ne se juge
     * pas public.
     *
     * @param array<mixed>|string|object $input
     */
    private static function textOf(array|string|object $input): ?string
    {
        if (\is_string($input)) {
            return $input;
        }

        if (!$input instanceof MessageBag) {
            return null;
        }

        $texts = [];

        foreach ($input->getMessages() as $message) {
            $content = $message->getContent();

            if (null === $content) {
                continue;
            }

            if ($message instanceof SystemMessage && \is_string($content) && str_starts_with($content, ResearchFinding::INSTRUCTION)) {
                $content = substr($content, \strlen(ResearchFinding::INSTRUCTION));
            }

            if (\is_string($content)) {
                $texts[] = $content;

                continue;
            }

            if (!\is_array($content)) {
                return null;
            }

            foreach ($content as $part) {
                $text = match (true) {
                    $part instanceof Text => $part->getText(),
                    $part instanceof Thinking => $part->getContent(),
                    $part instanceof ToolCall => $part->getName().' '.json_encode($part->getArguments(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                    default => null,
                };

                if (null === $text) {
                    return null;
                }

                $texts[] = $text;
            }
        }

        return implode("\n", $texts);
    }

    private function platformOf(ModelRoute $route): PlatformInterface
    {
        $platform = $this->platforms->get($route->platform);

        if ($platform instanceof RegionalPlatform) {
            $region = $route->region;

            if (null === $region || '' === $region) {
                throw new \LogicException(\sprintf('Le modèle « %s » passe par une plateforme régionale sans dire sa région.', $route->name));
            }

            $platform = $platform->in($region);
        }

        \assert($platform instanceof PlatformInterface);

        return $platform;
    }

    /**
     * Une conversation part avec sa consigne suivie des protections : une consigne réécrite sans
     * elles, ou une conversation sans consigne, les reçoit quand même, tant que les réglages ne les
     * coupent pas. Chaque image y part telle que
     * {@see SendableImage} la rend. Un fichier que la famille ne prend pas dans la réponse d'un outil
     * y est remplacé par une phrase qui le dit. Un texte à lire à voix haute part seul, sans consigne ni
     * protections : un modèle qui parle n'en suit aucune, et le fournisseur les refuse. Une autre
     * entrée (un texte à transformer en empreinte) n'a pas de consigne, et part telle quelle.
     *
     * @param array<mixed>|string|object $input
     *
     * @return array<mixed>|string|object
     */
    private function prepared(array|string|object $input, Family $family, bool $speaks): array|string|object
    {
        if (!$input instanceof MessageBag) {
            return $input;
        }

        if ($speaks) {
            return $input->withoutSystemMessage();
        }

        $content = $input->getSystemMessage()?->getContent();

        if (null !== $content && !\is_string($content)) {
            throw new \LogicException('Une consigne de l\'IA s\'écrit en texte, pour que ses protections s\'y ajoutent.');
        }

        $messages = array_map(static fn (MessageInterface $message): MessageInterface => self::withCarriedFiles(self::withCleanImages($message), $family), $input->getMessages());

        $prepared = new MessageBag(...$messages)->withId($input->getId());
        $instructions = Safeguards::onto($content ?? '', $this->safeguards, $this->protections);

        return '' === $instructions ? $prepared->withoutSystemMessage() : $prepared->withSystemMessage(new SystemMessage($instructions));
    }

    /**
     * La conversation, une phrase à la place de chaque fichier, joint par la personne ou montré par un
     * outil ; pour un modèle, à la place des seuls fichiers anciens qu'il ne sait pas lire.
     */
    private static function withoutFiles(MessageBag $messages, ?string $model): MessageBag
    {
        return Carried::without(
            $messages,
            static fn (ContentInterface $part): ContentInterface => new Text(\sprintf(self::REFUSED_FILE, strtr(Fence::name($part instanceof File ? $part->getFilename() ?? '' : ''), '[]', '()'))),
            $model,
        );
    }

    private static function withCarriedFiles(MessageInterface $message, Family $family): MessageInterface
    {
        if (!$message instanceof ToolCallMessage) {
            return $message;
        }

        $parts = array_map(static fn (ContentInterface $part): ContentInterface => $part instanceof Text || !$part instanceof File || FamilyDialect::carriesInToolResult($family, $part)
            ? $part
            : new Text(\sprintf(FamilyDialect::UNREADABLE_FILE, Fence::name($part->getFilename() ?? ''))), $message->getContent());

        return $parts === $message->getContent() ? $message : Message::ofToolCall($message->getToolCall(), ...$parts);
    }

    /**
     * Le message, ses images telles qu'elles partent ({@see SendableImage}).
     */
    private static function withCleanImages(MessageInterface $message): MessageInterface
    {
        if ($message instanceof UserMessage && $message->hasImageContent()) {
            return new UserMessage(...array_map(static fn (ContentInterface $part): ContentInterface => $part instanceof Image
                ? SendableImage::of($part) : $part, $message->getContent()));
        }

        if ($message instanceof ToolCallMessage && [] !== array_filter($message->getContent(), static fn (ContentInterface $part): bool => $part instanceof Image)) {
            return Message::ofToolCall($message->getToolCall(), ...array_map(static fn (ContentInterface $part): ContentInterface => $part instanceof Image
                ? SendableImage::of($part)
                : $part, $message->getContent()));
        }

        return $message;
    }

    /**
     * Le relevé d'une réponse arrivée mais illisible, s'il se trouve dans la réponse brute.
     *
     * @param array<string, mixed> $options
     */
    private function usageOfUnreadable(DeferredResult $deferred, array $options): ?TokenUsageInterface
    {
        try {
            return $deferred->getResultConverter()->getTokenUsageExtractor()?->extract($deferred->getRawResult(), $options);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<mixed>|null
     */
    private static function rawData(DeferredResult $deferred): ?array
    {
        try {
            return $deferred->getRawResult()->getData();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Un appel parti puis coupé, son délai dépassé, a pu être facturé : il s'écrit au journal comme
     * interrompu, au prix que l'appel a annoncé, sinon à celui de tout ce qu'il pouvait écrire,
     * pour que les plafonds le voient.
     *
     * @param array<string, mixed> $options
     */
    private function closeCut(OpenCall $call, \Throwable $failure, float|Money|null $estimate, array $options): void
    {
        $route = $call->route;
        $settings = $this->settings->current()?->settings();
        $charged = null === $settings ? null : Ceilings::moneyOf($estimate, $settings);

        if (null === $charged) {
            $longest = FamilyDialect::canonicalOptions($options)[PlatformOptions::MAX_OUTPUT_TOKENS] ?? FamilyDialect::defaultOptions($route->family)[PlatformOptions::MAX_OUTPUT_TOKENS] ?? null;
            $price = $route->tariff->at($call->startedAt);
            $charged = \is_int($longest) && null !== $price ? $price->cost(new Usage(output: $longest)) : null;
        }

        if (null === $charged) {
            $this->logger->warning('Un appel au modèle {model} a été coupé après son envoi sans estimation ni plafond d\'écriture : il est compté à zéro.', ['model' => $route->model]);
        }

        $this->close($call, Outcome::Interrupted, null, $failure, null, $charged);
    }

    /**
     * Ce que coûte une réponse en flux arrêtée avant sa fin : ce que le fournisseur en a dit, et au
     * moins le texte reçu, un token pour quatre caractères ; le texte envoyé de même quand il n'a
     * pas dit ce qu'il a lu. Nul sans prix connu.
     *
     * @param array<mixed>|string|object $input
     * @param array<mixed>|null          $raw
     */
    private static function chargeOf(OpenCall $call, ?TokenUsageInterface $reported, array|string|object $input, int $received, ?array $raw): ?Money
    {
        $family = $call->route->family;
        $told = null === $reported ? new Usage() : FamilyDialect::usage($family, $reported, FamilyDialect::searches($family, $reported, $raw));
        $read = $told->input + $told->cacheRead + $told->cacheWrite;

        return $call->route->tariff->at($call->startedAt)?->cost(new Usage(
            0 === $read ? intdiv(self::lengthOf($input) + 3, 4) : $told->input,
            $told->cacheRead,
            $told->cacheWrite,
            max($told->output, intdiv($received + 3, 4) - $told->thinking),
            $told->thinking,
            $told->searches,
        ));
    }

    /**
     * Combien de caractères de texte porte cette demande.
     *
     * @param array<mixed>|string|object $input
     */
    private static function lengthOf(array|string|object $input): int
    {
        if (!$input instanceof MessageBag) {
            return \is_string($input) ? mb_strlen($input) : 0;
        }

        $length = 0;

        foreach ($input->getMessages() as $message) {
            $content = $message->getContent();

            foreach (\is_array($content) ? $content : [$content] as $part) {
                $length += mb_strlen($part instanceof Text ? $part->getText() : (\is_string($part) ? $part : ''));
            }
        }

        return $length;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function estimateOf(array $options): float|Money|null
    {
        $estimate = $options[self::ESTIMATE] ?? null;

        return match (true) {
            $estimate instanceof Money => $estimate,
            \is_int($estimate), \is_float($estimate) => (float) $estimate,
            default => null,
        };
    }

    /**
     * @param array<mixed>|null $raw la réponse brute entière, ou ce qu'un flux en a relevé
     *
     * @return array{0: Money, 1: Money} ce que l'appel a coûté, dans la monnaie de sa facture puis dans celle des plafonds
     */
    private function close(OpenCall $call, Outcome $outcome, ?TokenUsageInterface $reported, ?\Throwable $error, ?array $raw = null, ?Money $charged = null): array
    {
        $again = Outcome::Failed === $outcome && null !== $error && null !== $call->waits
            && ProviderFailure::RateLimited === FailureReading::of($error)
            && $call->waits->reached($call->draft->askedWait ?? AskedWait::of($error, null, $this->clock->now()));

        // La place reste prise pendant la pause qui précède un nouvel essai.
        if (!$again) {
            $this->slots?->release($call);
        }

        $route = $call->route;
        $usage = null === $reported || !$outcome->isBilled()
            ? new Usage()
            : FamilyDialect::usage($route->family, $reported, FamilyDialect::searches($route->family, $reported, $raw));
        $price = $route->tariff->at($call->startedAt);

        if (null !== $call->context->run && null !== $this->found) {
            $this->found->add($call->context->run, FamilyDialect::sources($route->family, $raw));
        }

        if (null !== $charged) {
            $cost = $charged;
        } elseif (null === $price) {
            $this->logger->warning('Aucun prix connu pour le modèle {model} à la date de l\'appel : il est compté à zéro.', ['model' => $route->model]);
            $cost = Money::zero($call->exchange->reference);
        } else {
            $cost = $price->cost($usage);
        }

        $reference = $call->exchange->toReference($cost);

        $id = Uuid::v7()->toRfc4122();

        try {
            $this->log->record($this->recordOf($id, $call, $outcome, $usage, $cost, $reference, $again ? QuotaRetry::RETRIED : self::errorOf($error)));
        } catch (\Throwable $failure) {
            $this->logger->critical('Un appel au modèle {model} n\'a pas pu s\'écrire au journal : sa dépense manquera aux plafonds.', [
                'model' => $route->model,
                'outcome' => $outcome->value,
                'cost_micros' => $cost->micros,
                'currency' => $cost->currency->value,
                'exception' => $failure,
            ]);
        }

        $this->tracer?->finish($id, $call->draft, $outcome, $raw);

        return [$cost, $reference];
    }

    private static function errorOf(?\Throwable $error): ?string
    {
        return null === $error ? null : FailureReading::of($error)->value ?? new \ReflectionClass($error)->getShortName();
    }

    private function recordOf(string $id, OpenCall $call, Outcome $outcome, Usage $usage, Money $cost, Money $reference, ?string $error): CallRecord
    {
        $route = $call->route;

        return new CallRecord(
            id: $id,
            purpose: (string) $call->purpose->value,
            role: $call->role ?? $call->purpose->role(),
            model: $route->model,
            region: $route->region,
            startedAt: $call->startedAt,
            durationMs: intdiv(hrtime(true) - $call->startedNs, 1_000_000),
            outcome: $outcome,
            inputTokens: $usage->input,
            cacheReadTokens: $usage->cacheRead,
            cacheWriteTokens: $usage->cacheWrite,
            outputTokens: $usage->output,
            thinkingTokens: $usage->thinking,
            searches: $usage->searches,
            costMicros: $cost->micros,
            currency: $cost->currency,
            referenceCostMicros: $reference->micros,
            referenceCurrency: $reference->currency,
            error: $error,
            account: $call->context->account,
            subject: $call->context->subject,
            run: $call->context->run,
            stage: $call->context->stage,
            origin: $call->origin?->name,
            originCase: $call->origin?->case,
            originParent: $call->origin?->parent,
            toolsOffered: [] === $call->draft->offered ? null : LoggedTool::offered($call->draft->offered),
            toolsCalled: [] === $call->draft->offered ? null : LoggedTool::called(self::calledTools($call->draft), $call->draft->offered),
            brief: $call->brief?->toArray(),
        );
    }

    /**
     * Les noms des outils qu'offre un appel : ceux de l'application, puis ceux que le fournisseur
     * fait lui-même (la recherche sur internet, la lecture d'une page).
     *
     * @param array<string, mixed> $final
     *
     * @return list<string>
     */
    private static function toolNames(array $final): array
    {
        $tools = \is_array($final['tools'] ?? null) ? $final['tools'] : [];
        $server = \is_array($final['server_tools'] ?? null) ? $final['server_tools'] : [];
        $names = [
            ...array_map(static fn (Tool $tool): string => $tool->getName(), array_values(array_filter($tools, static fn (mixed $tool): bool => $tool instanceof Tool))),
            ...array_map(strval(...), array_keys(array_filter($server))),
        ];

        return array_values(array_unique($names));
    }

    /**
     * Les outils que la réponse demande, dans l'ordre : ceux de la réponse entière, ou ceux relevés
     * au fil d'une réponse en flux.
     *
     * @return list<string>
     */
    private static function calledTools(TraceDraft $draft): array
    {
        $result = $draft->result;
        $calls = match (true) {
            $result instanceof ToolCallResult => $result->getContent(),
            $result instanceof MultiPartResult => $result->asToolCallResult()?->getContent() ?? [],
            null === $result => $draft->streamedToolCalls,
            default => [],
        };

        return array_values(array_map(static fn (ToolCall $call): string => $call->getName(), $calls));
    }
}
