<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Approvals;
use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\Gateway\FoundSources;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\OutputGuard;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use ArnaudMoncondhuy\Synapse\ToolChoices;
use ArnaudMoncondhuy\Synapse\ToolStep;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Exception\MaxIterationsExceededException;
use Symfony\AI\Agent\Execution\Runner;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as ResultUpdate;
use Symfony\AI\Agent\Toolbox\FaultTolerantToolbox;
use Symfony\AI\Agent\Toolbox\SequentialToolExecutor;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResultConverter;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Text as TextContent;
use Symfony\AI\Platform\Message\Content\Text as TextPart;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Uid\Uuid;

/**
 * Une réponse qui peut se servir d'outils : le modèle demande, l'outil répond, et ainsi de suite
 * jusqu'à ce que le modèle conclue.
 *
 * La boucle est celle de Symfony AI ; ses bornes sont tenues ici. Chaque aller-retour passe par la
 * porte unique et se compte. Une réponse s'arrête quand elle a fait les allers-retours que les
 * réglages lui permettent, ou dépensé ce qu'ils lui accordent : un dernier tour, sans outil, dit
 * alors à la personne ce qui a réellement été fait, d'après le relevé des appels.
 */
final readonly class Assistant
{
    private const string WRAP_UP_RECORD = <<<'TXT'
        Tu ne peux plus appeler d'outil. La liste ci-dessous est le relevé exact des appels faits pendant cette réponse, avec leurs paramètres : ce qui n'y figure pas n'a PAS été fait. En quelques phrases, dis à la personne ce qui a réellement été fait, ce qui reste à faire, et propose-lui de te demander de continuer.
        TXT;

    /** Ce que le passage rapide répond, seul, pour laisser répondre le modèle de l'usage. */
    public const string HANDOVER = '[relais]';

    private const string QUICK = <<<'TXT'
        Tu réponds ici vite, sans outil ni recherche : ce qui se répond en quelques secondes se répond tout de suite. Quand bien répondre au dernier message demande un outil, une recherche, la lecture d'un document en entier ou une vraie réflexion, réponds seulement « [relais] », sans rien d'autre : une réflexion plus poussée, qui a les outils, répondra à ta place. Ne dis jamais que tu n'as pas accès à quelque chose : passe la main.
        TXT;

    private const string QUICK_SEEING_TOOLS = <<<'TXT'
        Tu réponds ici vite : ce qui se répond en quelques secondes se répond tout de suite. Les outils que tu vois sont ceux d'une réflexion plus poussée : dès que bien répondre au dernier message en demande un, appelle-le, sans rien écrire, et elle prend la suite. Toi, tu ne fais rien d'autre que répondre : ne dis jamais que tu viens de faire quelque chose, ni que tu vas le faire. Quand il faut une recherche sur internet, la lecture d'un document en entier ou une vraie réflexion, réponds seulement « [relais] », sans rien d'autre : elle répondra à ta place. Ne dis jamais que tu n'as pas accès à quelque chose : passe la main.
        TXT;

    private const string QUICK_WITH_TOOLS = <<<'TXT'
        Tu réponds ici vite. Ce qui se fait en quelques gestes avec tes outils — noter, dater, cocher, retrouver — se fait tout de suite, puis tu le dis en une ou deux phrases. Quand bien répondre au dernier message demande une recherche sur internet, la lecture d'un document en entier ou une vraie réflexion, réponds seulement « [relais] », sans rien d'autre : une réflexion plus poussée reprendra là où tu en es, sans refaire ce que tu as fait. Ne dis jamais que tu n'as pas accès à quelque chose : passe la main.
        TXT;

    /** Ce que la consigne d'un passage rapide ajoute quand le modèle de l'usage peut chercher. */
    private const string SEARCH_BEHIND = "\nLa réflexion plus poussée peut aussi chercher sur internet.";

    public const string REFUSED = 'La personne a refusé ce geste : il n\'a pas été fait.';

    /**
     * Combien de fois on redemande au modèle quand il conclut sans rien dire.
     */
    private const int SILENCES = 1;

    public function __construct(
        private Gateway $gateway,
        private ToolboxInterface $tools,
        private ToolAccess $access,
        private SettingsStore $settings,
        private CallLog $log,
        private RunScope $scope,
        private ?LoggerInterface $logger = null,
        private ?Features $features = null,
        private OutputGuard $guard = new OutputGuard(),
        private ?FoundSources $found = null,
        private ?GestureQuota $quota = null,
        private ?Approvals $approvals = null,
        private ?ToolChoices $choices = null,
        private bool $quick = true,
        private Brief $brief = new Brief(),
        private ?Protections $protections = null,
    ) {
    }

    /**
     * Une réponse qui finit par une conclusion : mêmes outils et mêmes gardes, avec l'outil
     * « conclude » en plus, et sans passage rapide, qui répondrait sans conclure. Elle cherche sur
     * internet par l'outil de recherche ({@see self::searchThroughTool()}), sauf quand `$tools` l'écarte.
     *
     * @internal
     *
     * @param int               $reads les outils ouverts au plus avant de conclure
     * @param list<string>|null $tools
     *
     * @return array{Answer, array<mixed>|null} la réponse, et ce que le modèle a conclu ; nul quand il n'a pas conclu
     */
    public function concluding(Purpose $purpose, MessageBag $messages, CallContext $context, int $reads, ?array $tools = null): array
    {
        $conclusion = new Conclusion($this->tools, $this->access, $reads);
        $answer = new self($this->gateway, $conclusion, $conclusion, $this->settings, $this->log, $this->scope, $this->logger, $this->features, $this->guard, $this->found, $this->quota, $this->approvals, $this->choices, false, protections: $this->protections)
            ->answer(
                $purpose,
                $messages,
                $context,
                null === $tools || \in_array(WebResearch::TOOL, $tools, true) ? $this->searchThroughTool() : [],
                null === $tools ? null : [...$tools, Conclusion::NAME],
            );

        return [$answer, $conclusion->concluded];
    }

    /**
     * @param list<Capability>  $capabilities ce que le fournisseur peut faire lui-même pendant la réponse
     * @param list<string>|null $tools        les outils permis à cette réponse ; nul, tous ceux que la personne a le droit d'utiliser
     *
     * @throws NoSettings
     */
    public function answer(Purpose $purpose, MessageBag $messages, CallContext $context = new CallContext(), array $capabilities = [], ?array $tools = null): Answer
    {
        return self::drain($this->guarded($this->start($purpose, $messages, $context, $capabilities, $tools, false)));
    }

    /**
     * La même réponse, donnée en direct : chaque étape et chaque morceau de texte sortent dès qu'ils
     * arrivent, ainsi que la conversation après chaque tour d'outils ; la réponse entière est le
     * retour du générateur.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return \Generator<int, Step|Text|Checkpoint, mixed, Answer>
     *
     * @throws NoSettings
     */
    public function answerLive(Purpose $purpose, MessageBag $messages, CallContext $context = new CallContext(), array $capabilities = [], ?array $tools = null): \Generator
    {
        return $this->guarded($this->start($purpose, $messages, $context, $capabilities, $tools, true));
    }

    /**
     * Reprend une réponse arrêtée sur des gestes, avec ce que la personne en a décidé.
     *
     * @param array<string, bool> $decisions pour chaque geste en attente, par son identifiant : accepté ou non
     *
     * @throws \LogicException quand la réponse n'attend pas d'accord, ou qu'un geste reste sans décision
     */
    public function resume(Answer $paused, array $decisions): Answer
    {
        return self::drain($this->guarded($this->resuming($paused, $decisions, false)));
    }

    /**
     * @param array<string, bool> $decisions
     *
     * @return \Generator<int, Step|Text|Checkpoint, mixed, Answer>
     *
     * @throws \LogicException
     */
    public function resumeLive(Answer $paused, array $decisions): \Generator
    {
        return $this->guarded($this->resuming($paused, $decisions, true));
    }

    /**
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return \Generator<int, Step|Text|Checkpoint, mixed, Answer>
     */
    private function start(Purpose $purpose, MessageBag $messages, CallContext $context, array $capabilities, ?array $tools, bool $live): \Generator
    {
        $context = null === $context->run ? $context->withRun(Uuid::v7()->toRfc4122()) : $context;

        $settings = $this->settings->current()?->settings();

        if ($this->quick && true === $settings?->quickToolsFor($purpose, $context->pace) && null !== $settings->quickFor($purpose, $context->pace)) {
            $quick = yield from $this->quicklyWithTools($purpose, $messages, $context, $capabilities, $tools, $live);

            if ($quick instanceof Answer) {
                return $quick;
            }

            return yield from $this->run(new Answer(Ending::Answered, null, $quick['messages'], $messages, $purpose, $context, [], $quick['made'], null, $capabilities, $tools), $live);
        }

        $quick = $this->quickly($purpose, $messages, $context, $capabilities, $tools);

        if (null !== $quick) {
            if ($live) {
                yield new Text($quick);
            }

            return new Answer(Ending::Answered, new TextResult($quick), $messages->with(Message::ofAssistant($quick)), $messages, $purpose, $context, [], [], null, $capabilities, $tools);
        }

        return yield from $this->run(new Answer(Ending::Answered, null, $messages, $messages, $purpose, $context, [], [], null, $capabilities, $tools), $live);
    }

    /**
     * Le passage rapide, quand l'usage ou l'allure du fil en déclare un : son modèle répond de
     * lui-même, sans capacité, ou passe la main. Sa dépense se compte dans la réponse, qu'il ait
     * répondu ou non ; une panne laisse répondre le modèle de l'usage.
     *
     * Il voit les outils de la réponse entière, et n'en exécute aucun : en appeler un passe la main,
     * et ce qu'il a écrit à côté se perd. Le modèle de l'usage repart de la conversation d'origine.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return string|null sa réponse, ou nul quand le modèle de l'usage doit répondre
     *
     * @throws CeilingReached
     */
    private function quickly(Purpose $purpose, MessageBag $messages, CallContext $context, array $capabilities, ?array $tools): ?string
    {
        if (!$this->quick || null === $this->settings->current()?->settings()->quickFor($purpose, $context->pace)) {
            return null;
        }

        $seen = new GuardedToolbox($this->tools, $this->access, $this->toolsFor($capabilities, $tools), $this->features, $context, choices: $this->choices)->getTools();
        $original = [] === $seen ? self::withoutToolExchanges($messages) : $messages;
        $system = $original->getSystemMessage()?->getContent();
        $quick = [] === $seen ? self::QUICK : self::QUICK_SEEING_TOOLS;

        if (\in_array(Capability::WebSearch, $this->capabilitiesFor($capabilities), true)) {
            $quick .= self::SEARCH_BEHIND;
        }

        $asked = $original->withSystemMessage(Message::forSystem((\is_string($system) && '' !== $system ? $system."\n\n" : '').$this->brief->own('Consigne du passage rapide', $quick)));

        try {
            $result = $this->gateway->ask($purpose, $asked, [] === $seen ? [] : ['tools' => $seen], $context->quickly());
        } catch (CeilingReached $refusal) {
            throw $refusal;
        } catch (\Throwable $failure) {
            $this->logger?->warning('Le passage rapide de l\'usage {purpose} n\'a pas répondu : {exception}, code {code}.', ['purpose' => $purpose->value, 'exception' => $failure::class, 'code' => $failure->getCode()]);

            return null;
        }

        if ($result instanceof ToolCallResult || ($result instanceof MultiPartResult && null !== $result->asToolCallResult())) {
            return null;
        }

        $text = trim(Answer::textOf($result));

        return '' === $text || str_contains(mb_strtolower($text), self::HANDOVER) ? null : $text;
    }

    /**
     * Le passage rapide qui peut se servir des outils : son modèle fait ce qui se fait en quelques
     * gestes, et passe la main pour le reste. Il ne cherche pas sur internet. Ce qu'il écrit ne se
     * montre qu'une fois sûr qu'il ne passe pas la main ; ses étapes se montrent en direct. Ce que
     * ses outils ont fait reste dans la conversation que reprend le modèle de l'usage, qui ne le
     * refait pas. Une panne passe la main de même.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return \Generator<int, Step|Text|Checkpoint, mixed, Answer|array{messages: MessageBag, made: list<string>}> sa réponse, ou de quoi la poursuivre
     *
     * @throws CeilingReached
     */
    private function quicklyWithTools(Purpose $purpose, MessageBag $messages, CallContext $context, array $capabilities, ?array $tools, bool $live): \Generator
    {
        $system = $messages->getSystemMessage()?->getContent();
        $original = \is_string($system) && '' !== $system ? $system : null;
        $quick = self::QUICK_WITH_TOOLS;

        if (\in_array(Capability::WebSearch, $capabilities, true)) {
            $quick .= self::SEARCH_BEHIND;
        }

        $asked = $messages->withSystemMessage(Message::forSystem((null === $original ? '' : $original."\n\n").$this->brief->own('Consigne du passage rapide', $quick)));
        $own = $this->toolsFor([], $tools);
        $held = [];
        $lastRound = $asked;

        try {
            $quickRun = $this->run(new Answer(Ending::Answered, null, $asked, $asked, $purpose, $context->quickly(), [], [], null, [], $own), $live);

            foreach ($quickRun as $event) {
                if ($event instanceof Text) {
                    $held[] = $event;

                    continue;
                }

                if ($event instanceof Checkpoint) {
                    $lastRound = $event->messages;
                }

                yield $event;
            }

            $answer = $quickRun->getReturn();
        } catch (CeilingReached $refusal) {
            throw $refusal;
        } catch (\Throwable $failure) {
            $this->logger?->warning('Le passage rapide de l\'usage {purpose} n\'a pas répondu : {exception}, code {code}.', ['purpose' => $purpose->value, 'exception' => $failure::class, 'code' => $failure->getCode()]);

            return ['messages' => self::handedOver($lastRound, $original), 'made' => []];
        }

        if (Ending::Answered !== $answer->ending || !str_contains(mb_strtolower($answer->text()), self::HANDOVER)) {
            foreach ($held as $text) {
                yield $text;
            }

            return new Answer($answer->ending, $answer->result, self::handedOver($answer->messages, $original), $messages, $purpose, $context, $answer->pending, $answer->made, $answer->endedBy, $capabilities, $tools, $answer->shown, $answer->sources);
        }

        return ['messages' => self::handedOver($answer->messages, $original), 'made' => $answer->made];
    }

    /**
     * La conversation du passage rapide rendue à la consigne de l'application, sans le relais
     * qu'il a répondu.
     */
    private static function handedOver(MessageBag $messages, ?string $system): MessageBag
    {
        $kept = array_values(array_filter($messages->getMessages(), static fn (MessageInterface $message): bool => !$message instanceof SystemMessage));
        $last = end($kept);

        if ($last instanceof AssistantMessage && !$last->hasToolCalls() && str_contains(mb_strtolower((string) $last->asText()), self::HANDOVER)) {
            array_pop($kept);
        }

        $bag = new MessageBag(...$kept)->withId($messages->getId());

        return null === $system ? $bag : $bag->withSystemMessage(Message::forSystem($system));
    }

    /**
     * @param array<string, bool> $decisions
     *
     * @return \Generator<int, Step|Text|Checkpoint, mixed, Answer>
     */
    private function resuming(Answer $paused, array $decisions, bool $live): \Generator
    {
        if (Ending::AwaitingApproval !== $paused->ending) {
            throw new \LogicException('Cette réponse n\'attend l\'accord de personne.');
        }

        foreach ($paused->pending as $gesture) {
            if (!\array_key_exists($gesture->id(), $decisions)) {
                throw new \LogicException(\sprintf('Le geste « %s » attend encore une décision.', $gesture->description));
            }
        }

        $toolbox = new GuardedToolbox($this->tools, $this->access, $this->toolsFor($paused->capabilities, $paused->tools), $this->features, $paused->context, $this->quota, $this->approvals, $this->choices, $this->protections);
        $executor = new FaultTolerantToolbox(new ReadableFailuresToolbox($toolbox, $this->logger));
        $converter = new ToolResultConverter();
        $messages = $paused->messages;

        foreach ($paused->pending as $gesture) {
            if ($decisions[$gesture->id()]) {
                yield new Step(Step::GESTURE, $gesture->call->getName());
                $toolbox->approve($gesture->id());
                $outcome = $this->scope->during($paused->purpose, $paused->context, static fn (): ?string => $converter->convert($executor->execute($gesture->call)));
            } else {
                $outcome = self::REFUSED;
            }

            $messages = self::replaceToolResult($messages, \count($paused->asked->getMessages()), $gesture->id(), $outcome ?? '');
            self::keepProduced($messages, $toolbox->takeProduced());
        }

        $made = [...$paused->made, ...$toolbox->made()];

        yield new Checkpoint($messages);

        if (null !== $paused->endedBy) {
            return new Answer(Ending::EndedByTool, $paused->result, $messages, $paused->asked, $paused->purpose, $paused->context, [], $made, $paused->endedBy, $paused->capabilities, $paused->tools);
        }

        return yield from $this->run(new Answer(Ending::Answered, null, $messages, $paused->asked, $paused->purpose, $paused->context, [], $made, null, $paused->capabilities, $paused->tools), $live);
    }

    /**
     * Ce qu'il faut demander pour qu'une réponse faite sans la personne cherche sur internet par
     * l'outil de recherche, quand l'application l'offre. Rien sinon : le fournisseur chercherait
     * lui-même, avec sous les yeux tout ce que la réponse lui envoie.
     *
     * @internal
     *
     * @return list<Capability>
     */
    public function searchThroughTool(): array
    {
        return $this->searchesByTool() ? [Capability::WebSearch] : [];
    }

    /**
     * Si l'application offre l'outil qui demande une recherche ({@see WebResearch::TOOL}) : la
     * réponse cherche alors par lui, et jamais d'elle-même.
     */
    private function searchesByTool(): bool
    {
        foreach ($this->tools->getTools() as $tool) {
            if (WebResearch::TOOL === $tool->getName()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ce que le fournisseur fait lui-même pendant la réponse : tout ce qu'elle demande, sauf la
     * recherche sur internet quand l'outil de recherche la remplace. Le fil, la consigne et ce que
     * la réponse sait de la personne ne partent ainsi jamais dans un appel qui cherche.
     *
     * @param list<Capability> $capabilities
     *
     * @return list<Capability>
     */
    private function capabilitiesFor(array $capabilities): array
    {
        if (!\in_array(Capability::WebSearch, $capabilities, true) || !$this->searchesByTool()) {
            return $capabilities;
        }

        return array_values(array_filter($capabilities, static fn (Capability $capability): bool => Capability::WebSearch !== $capability));
    }

    /**
     * Les outils permis à la réponse : ceux qui vont sur internet, chercher ou lire une page, seulement
     * quand elle peut chercher.
     *
     * @param list<Capability>  $capabilities
     * @param list<string>|null $tools
     *
     * @return list<string>|null
     */
    private function toolsFor(array $capabilities, ?array $tools): ?array
    {
        if (\in_array(Capability::WebSearch, $capabilities, true)) {
            return null === $tools || !$this->searchesByTool() ? $tools : array_values(array_unique([...$tools, WebResearch::TOOL]));
        }

        $all = array_map(static fn (Tool $tool): string => $tool->getName(), $this->tools->getTools());
        $online = [WebResearch::TOOL, WebBrowser::TOOL];

        return [] === array_intersect($all, $online) ? $tools : array_values(array_diff($tools ?? $all, $online));
    }

    /**
     * Vrai quand la réponse a déjà lu un texte venu du dehors — dans le message auquel elle répond,
     * par un fichier joint ou cité, encadré dans la consigne, dans les notes d'un autre compte sur le sujet, ou par un outil depuis qu'elle a commencé — ou que le fournisseur
     * peut chercher lui-même sur internet pendant qu'elle se fait. Une recherche faite par l'outil de
     * recherche ne compte qu'une fois faite : le résumé qu'il rend est un texte du dehors.
     */
    private function readOutside(Answer $request): bool
    {
        if ([] !== array_uintersect([Capability::WebSearch, Capability::PageReading], $this->capabilitiesFor($request->capabilities), static fn (Capability $one, Capability $other): int => $one->value <=> $other->value)) {
            return true;
        }

        $instructions = (string) $request->asked->getSystemMessage()?->getContent();

        if (str_contains($instructions, Fence::OTHERS_NOTES) || Fence::holds($instructions)) {
            return true;
        }

        foreach (array_reverse($request->asked->getMessages()) as $message) {
            if (!$message instanceof UserMessage) {
                break;
            }

            if (self::carriesOutside($message)) {
                return true;
            }
        }

        foreach (\array_slice($request->messages->getMessages(), \count($request->asked->getMessages())) as $message) {
            if ($message instanceof ToolCallMessage && self::carriesOutside($message)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vrai quand le message porte un texte encadré, ou un fichier qu'un autre a pu écrire. Un
     * enregistrement est la parole de la personne.
     */
    private static function carriesOutside(UserMessage|ToolCallMessage $message): bool
    {
        foreach ($message->getContent() as $part) {
            if ($part instanceof TextPart ? Fence::framed($part->getText()) : !$part instanceof Audio) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return \Generator<int, Step|Text|Checkpoint, mixed, Answer>
     *
     * @throws NoSettings
     */
    private function run(Answer $request, bool $live, int $silences = 0): \Generator
    {
        $settings = $this->settings->current()?->settings() ?? throw NoSettings::yet();
        $toolbox = new GuardedToolbox($this->tools, $this->access, $this->toolsFor($request->capabilities, $request->tools), $this->features, $request->context, $this->quota, $this->approvals, $this->choices, $this->protections);

        if ($this->readOutside($request)) {
            $toolbox->readOutside();
        }
        $platform = new PurposePlatform($this->gateway, $this->log, $request->purpose, $request->context, $this->capabilitiesFor($request->capabilities), $settings->answerCeilingFor($request->purpose), $live);
        // Les allers-retours déjà faits par la réponse, avant une reprise ou une relance, se
        // décomptent de ceux qui lui sont permis.
        $rounds = max(0, $settings->roundsFor($request->purpose) - self::roundsMade($request));
        $runner = new Runner($platform, new FaultTolerantToolbox(new ReadableFailuresToolbox($toolbox, $this->logger)), new BoundedToolExecutor(new SequentialToolExecutor(new FaultTolerantToolbox(new ReadableFailuresToolbox($toolbox, $this->logger)))), $rounds, false, new RunEvents($toolbox));

        $lastRound = $request->messages;
        $update = null;
        $rounds = new \ArrayObject();
        $onRound = static function (MessageBag $round) use (&$lastRound, $rounds, $toolbox): void {
            self::keepProduced($round, $toolbox->takeProduced());
            $lastRound = $round;
            $rounds->append($round);
        };
        $updates = $runner->run('synapse', $request->messages, [], null, $onRound);
        $kept = 0;

        try {
            // La boucle exécute les outils pendant qu'on la fait avancer : chaque pas se fait dans la
            // portée de la réponse, et ce que fait l'appelant entre deux pas n'y est pas.
            $this->scope->during($request->purpose, $request->context, static fn (): mixed => $updates->current());

            while ($updates->valid()) {
                $current = $updates->current();

                if ($current instanceof ResultUpdate) {
                    $update = $current;

                    break;
                }

                if ($current instanceof Progress && null !== $shown = $this->shown($current)) {
                    yield $shown;
                }

                $advance = static function () use ($updates): void {
                    $updates->next();
                };

                try {
                    if ($current instanceof Progress && Progress::STAGE_TOOL_CALL === $current->getStage() && $current->getPayload() instanceof ToolCall && WebBrowser::TOOL === $current->getPayload()->getName()) {
                        yield from $this->scope->stepping($request->purpose, $request->context, $advance);
                    } else {
                        $this->scope->during($request->purpose, $request->context, $advance);
                    }
                } catch (\Throwable $failure) {
                    // Le tour d'outils qui précède la panne est fait : il se garde avant qu'elle ne
                    // remonte.
                    if (\count($rounds) > $kept) {
                        yield new Checkpoint($lastRound);
                    }

                    throw $failure;
                }

                if (\count($rounds) > $kept) {
                    $kept = \count($rounds);

                    yield new Checkpoint($lastRound);
                }
            }
        } catch (MaxIterationsExceededException) {
            return yield from $this->wrapUp($request, [...$request->made, ...$toolbox->made()], Ending::RoundLimit, 'Tu as atteint le nombre d\'allers-retours d\'outils permis pour cette réponse, avant d\'avoir fini ce qu\'elle demandait.', $lastRound, $live);
        } catch (AnswerCeilingReached) {
            return yield from $this->wrapUp($request, [...$request->made, ...$toolbox->made()], Ending::CostLimit, 'Tu as atteint la dépense permise pour cette réponse, avant d\'avoir fini ce qu\'elle demandait.', $lastRound, $live);
        }

        \assert(null !== $update);
        $made = [...$request->made, ...$toolbox->made()];
        $files = $toolbox->takeFiles();

        if ([] !== $files) {
            $lastRound = self::withToolFiles($lastRound, \count($request->asked->getMessages()), $files);

            if (!$toolbox->hasPending() && null === $toolbox->endedBy()) {
                // La boucle s'est arrêtée pour que les fichiers rejoignent la réponse de leur outil :
                // elle reprend avec eux, sans refaire ce qui est fait.
                return yield from $this->run(new Answer(Ending::Answered, null, $lastRound, $request->asked, $request->purpose, $request->context, [], $made, null, $request->capabilities, $request->tools), $live, $silences);
            }
        }

        if ($toolbox->hasPending()) {
            // Un outil qui clôt la réponse, appelé dans le même tour qu'un geste, la clora une fois
            // le geste décidé.
            $ended = self::toolResult($lastRound, $toolbox->endedBy());

            return new Answer(Ending::AwaitingApproval, null === $ended ? null : new TextResult($ended), $lastRound, $request->asked, $request->purpose, $request->context, $toolbox->takePending(), $made, null === $ended ? null : $toolbox->endedBy(), $request->capabilities, $request->tools);
        }

        $endedBy = $toolbox->endedBy();
        $result = $update->getResult();

        if (null === $endedBy && '' === trim(Answer::textOf($result)) && $silences < self::SILENCES) {
            // Le modèle n'a rien dit : on lui redemande, depuis le dernier tour d'outils, sans refaire
            // ce qui est fait.
            return yield from $this->run(new Answer(Ending::Answered, null, $lastRound, $request->asked, $request->purpose, $request->context, [], $made, null, $request->capabilities, $request->tools), $live, $silences + 1);
        }

        return new Answer(
            null === $endedBy ? Ending::Answered : Ending::EndedByTool,
            $result,
            $update->getMessages() ?? $lastRound,
            $request->asked,
            $request->purpose,
            $request->context,
            [],
            $made,
            $endedBy,
            $request->capabilities,
            $request->tools,
        );
    }

    private function shown(Progress $progress): Step|Text|null
    {
        $payload = $progress->getPayload();

        return match ($progress->getStage()) {
            Progress::STAGE_MODEL_REQUEST => new Step(Step::THINKING),
            Progress::STAGE_TOOL_CALL => $payload instanceof ToolCall ? new Step($this->stepOf($payload->getName()), $payload->getName()) : null,
            Progress::STAGE_DELTA => $payload instanceof TextDelta ? new Text($payload->getText()) : null,
            default => null,
        };
    }

    /**
     * Ce que la personne lit pendant qu'un outil travaille : l'étape qu'il déclare, ou la phrase commune.
     */
    public function stepOf(string $tool): string
    {
        foreach ($this->tools->getTools() as $known) {
            if ($known->getName() !== $tool) {
                continue;
            }

            $class = $known->getReference()->getClass();

            if (class_exists($class)) {
                foreach (new \ReflectionClass($class)->getAttributes(ToolStep::class) as $attribute) {
                    return $attribute->newInstance()->label;
                }
            }
        }

        return Step::TOOL;
    }

    /**
     * Le dernier tour : la conversation d'origine, sans outil, et la consigne de conclure avec le
     * relevé des appels faits. Il se compte dans la réponse, mais n'est pas arrêté par son plafond.
     * La conversation rendue garde les échanges d'outils de la réponse, suivis de sa conclusion.
     *
     * @param list<string> $made
     *
     * @return \Generator<int, Step|Text, mixed, Answer>
     */
    private function wrapUp(Answer $request, array $made, Ending $ending, string $reason, MessageBag $lastRound, bool $live): \Generator
    {
        $original = self::withoutToolExchanges($request->asked);
        $record = [] === $made ? 'Aucun appel d\'outil n\'a été fait.' : "Les appels faits, dans l'ordre :\n- ".implode("\n- ", $made);
        $system = $original->getSystemMessage()?->getContent();
        $instruction = $this->brief->own('Consigne pour conclure', $reason.' '.self::WRAP_UP_RECORD."\n\n".$record);
        $messages = $original->withSystemMessage(Message::forSystem((\is_string($system) && '' !== $system ? $system."\n\n" : '').$instruction));

        if ($live) {
            $text = '';

            foreach ($this->gateway->stream($request->purpose, $messages, [], $request->context)->getContent() as $delta) {
                if ($delta instanceof TextDelta) {
                    $text .= $delta->getText();

                    yield new Text($delta->getText());
                }
            }

            $result = new TextResult($text);
        } else {
            $result = $this->gateway->ask($request->purpose, $messages, [], $request->context);
        }

        return new Answer($ending, $result, $lastRound->with(Message::ofAssistant($result)), $request->asked, $request->purpose, $request->context, [], $made, null, $request->capabilities, $request->tools);
    }

    private static function roundsMade(Answer $request): int
    {
        $count = static fn (MessageBag $messages): int => \count(array_filter($messages->getMessages(), static fn (MessageInterface $message): bool => $message instanceof AssistantMessage && $message->hasToolCalls()));

        return max(0, $count($request->messages) - $count($request->asked));
    }

    /**
     * @param \Generator<int, Step|Text|Checkpoint, mixed, Answer> $live
     */
    /**
     * La réponse passée au garde-fou de sortie : son texte en direct sans brouillon de réflexion,
     * puis son texte entier nettoyé, à l'écran comme dans la conversation gardée, et les pages
     * trouvées en cherchant sur internet. Une réponse qui attend un accord les garde pour sa reprise.
     *
     * @param \Generator<int, Step|Text|Checkpoint, mixed, Answer> $live
     *
     * @return \Generator<int, Step|Text|Checkpoint, mixed, Answer>
     */
    private function guarded(\Generator $live): \Generator
    {
        $thinking = new ThinkingFilter();

        foreach ($live as $event) {
            if ($event instanceof Text) {
                $text = $thinking->push($event->text);

                if ('' !== $text) {
                    yield new Text($text);
                }

                continue;
            }

            yield $event;
        }

        $rest = $thinking->flush();

        if ('' !== $rest) {
            yield new Text($rest);
        }

        $answer = $live->getReturn();
        $raw = $answer->text();
        $clean = $this->guard->clean($raw, array_values(array_map(static fn (Tool $tool): string => $tool->getName(), $this->tools->getTools())));

        $sources = Ending::AwaitingApproval === $answer->ending || null === $this->found ? [] : $this->found->take($answer->run());

        if ($clean === $raw && [] === $sources) {
            return $answer;
        }

        $messages = $answer->messages;
        $all = $messages->getMessages();
        $last = end($all);

        if ($clean !== $raw && $last instanceof AssistantMessage && !$last->hasToolCalls() && $last->asText() === $raw) {
            $messages = $messages->replace($last->getId(), new AssistantMessage(...$last->getThinking(), ...[new TextContent($clean)]));
        }

        return $answer->finished($clean === $raw ? $answer->shown : $clean, $messages, $sources);
    }

    private static function drain(\Generator $live): Answer
    {
        foreach ($live as $ignored) {
            // La réponse entière est le retour du générateur.
        }

        return $live->getReturn();
    }

    /**
     * La conversation sans les échanges d'outils des tours passés : un tour sans outil ne peut pas
     * les porter. Les réflexions des réponses gardées partent aussi : Claude ne lit une réflexion
     * que dans la conversation qui l'a produite, et celle-ci a perdu les échanges qui la
     * précédaient.
     */
    private static function withoutToolExchanges(MessageBag $messages): MessageBag
    {
        $kept = [];

        foreach ($messages->getMessages() as $message) {
            if ($message instanceof ToolCallMessage || ($message instanceof AssistantMessage && $message->hasToolCalls())) {
                continue;
            }

            if ($message instanceof AssistantMessage && $message->hasThinking()) {
                $parts = array_values(array_filter($message->getContent(), static fn (ContentInterface $part): bool => !$part instanceof Thinking));

                if ([] === $parts) {
                    continue;
                }

                $message = new AssistantMessage(...$parts);
            }

            $kept[] = $message;
        }

        return new MessageBag(...$kept)->withId($messages->getId());
    }

    private static function toolResult(MessageBag $messages, ?string $tool): ?string
    {
        foreach ($messages->getMessages() as $message) {
            if (null !== $tool && $message instanceof ToolCallMessage && $message->getToolCall()->getName() === $tool) {
                return $message->asText();
            }
        }

        return null;
    }

    /**
     * La conversation où la réponse de chaque outil porte les fichiers qu'il a remis au modèle.
     *
     * @param int                                   $from  où commence la réponse en cours : un appel plus ancien peut porter le même identifiant
     * @param array<string, list<ContentInterface>> $files par l'identifiant de l'appel
     */
    private static function withToolFiles(MessageBag $messages, int $from, array $files): MessageBag
    {
        foreach (\array_slice($messages->getMessages(), $from) as $message) {
            if ($message instanceof ToolCallMessage && isset($files[$message->getToolCall()->getId()])) {
                $filled = Message::ofToolCall($message->getToolCall(), ...[...$message->getContent(), ...$files[$message->getToolCall()->getId()]]);
                $filled->getMetadata()->set($message->getMetadata()->all());
                $messages = $messages->replace($message->getId(), $filled);
            }
        }

        return $messages;
    }

    /**
     * Range ce qu'un outil a produit pour la personne, comme les fichiers d'un calcul ou les étapes d'une
     * lecture, dans les métadonnées de son message, où le modèle ne le lit pas
     * ({@see ComputedResult::FILES}, {@see ReadPage::DETAILS}).
     *
     * @param array<string, array<string, mixed>> $produced par l'identifiant de l'appel, le dernier qui le porte
     */
    private static function keepProduced(MessageBag $messages, array $produced): void
    {
        foreach (array_reverse($messages->getMessages()) as $message) {
            if ([] === $produced) {
                return;
            }

            $id = $message instanceof ToolCallMessage ? $message->getToolCall()->getId() : null;

            if (null !== $id && isset($produced[$id])) {
                $message->getMetadata()->set($produced[$id] + $message->getMetadata()->all());
                unset($produced[$id]);
            }
        }
    }

    /**
     * La conversation où le geste décidé a sa réponse à la place de son attente. Seul un message de
     * la réponse en cours qui attend encore se remplace.
     */
    private static function replaceToolResult(MessageBag $messages, int $from, string $callId, string $outcome): MessageBag
    {
        foreach (\array_slice($messages->getMessages(), $from) as $message) {
            if ($message instanceof ToolCallMessage && $message->getToolCall()->getId() === $callId && GuardedToolbox::AWAITING_APPROVAL === $message->asText()) {
                return $messages->replace($message->getId(), Message::ofToolCall($message->getToolCall(), $outcome));
            }
        }

        throw new \LogicException(\sprintf('L\'appel « %s » ne figure pas dans la conversation.', $callId));
    }
}
