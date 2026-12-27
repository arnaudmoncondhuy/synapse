<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\ApprovalQuestion;
use ArnaudMoncondhuy\Synapse\Approvals;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\LendsRights;
use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use ArnaudMoncondhuy\Synapse\ToolChoices;
use ArnaudMoncondhuy\Synapse\ToolConsent;
use ArnaudMoncondhuy\Synapse\ToolPlaces;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Les outils d'une réponse, tels que la personne a le droit de s'en servir.
 *
 * Un outil interdit, que la réponse ne permet pas, ou dont l'option est coupée pour la personne,
 * n'est pas montré au modèle, et il est refusé
 * s'il est demandé quand même, comme un outil qui n'existe pas : la réponse continue. Un geste ne
 * s'exécute pas : il attend l'accord de la personne, et une réponse n'en propose qu'un nombre borné.
 * Ce qui attend est l'appel tel que la personne le lit, sans signe invisible ({@see AcceptedArguments}).
 * Chaque appel fait est relevé, pour qu'une réponse arrêtée dise exactement ce qui a été fait.
 * Les fichiers qu'un outil remet au modèle se mettent de côté : la boucle ne sait en transmettre
 * que le texte, et c'est l'assistant qui les rend au modèle. Un texte venu du dehors part dans son
 * cadre. Un outil que les réglages bornent (`ceilings.gestures`) ne sert plus, la limite
 * atteinte pour la personne : le modèle l'apprend, et la réponse continue. Quand l'application
 * décide des accords ({@see Approvals}), sa réponse remplace celle du paquet, sauf pendant une
 * répétition. Une réponse faite hors de la requête de la personne (`CallContext::$away`) prend
 * ses droits du compte, tels que l'application les prête. Un outil d'un serveur MCP distant
 * ({@see RemoteTool}) est permis par son nom ou par celui de son serveur ({@see ToolPlaces::server()}),
 * et attend l'accord de la personne tant que son serveur ne l'annonce pas en lecture seule.
 *
 * La personne règle chaque outil ({@see ToolChoices}) : interdit, il n'est ni montré ni exécuté ;
 * sur demande, il attend son accord à chaque appel, et un réveil, qui n'a personne à qui demander,
 * ne le voit pas ; tout le temps, il se fait sans accord, sauf après un texte venu du dehors s'il
 * n'est pas en lecture seule. L'application peut être plus prudente que la personne, jamais moins.
 * Les réglages peuvent couper cette attente après un texte venu du dehors
 * ({@see Protection::OutsideApproval}) : restent la règle de l'outil et le choix de la personne.
 */
final class GuardedToolbox implements ToolboxInterface
{
    public const string AWAITING_APPROVAL = 'Ce geste attend l\'accord de la personne : il n\'a pas encore été fait.';

    /** Le plus de gestes qu'une réponse propose à la personne. */
    public const int GESTURES_PER_ANSWER = 10;

    public const string TOO_MANY_GESTURES = 'Pas proposé : une réponse propose au plus '.self::GESTURES_PER_ANSWER.' gestes à la personne. Dis-lui ce qui reste à faire, elle le redemandera.';

    public const string GESTURE_LIMIT = 'Pas fait : « %s » se fait au plus %d fois %s pour la personne, et c\'est déjà fait. Dis-le-lui ; elle pourra le refaire plus tard.';

    public const string OUTSIDE_GESTURE = '%s. La réponse a lu un texte venu du dehors : elle ne change rien sans votre accord.%s';

    /** Un appel que l'application soumet à l'accord de la personne sans qu'il soit un geste. */
    public const string ASKED_GESTURE = '%s.%s';

    /** Le schéma d'un outil de l'application qui n'annonce aucun paramètre. */
    private const array NO_FIELD = ['additionalProperties' => false];

    public const string UNKNOWN_FIELD = 'Pas fait : cet outil n\'a pas de champ « %s », et la personne accepterait une chose qui ne se ferait pas. Refais la demande avec les seuls champs de l\'outil.';

    public const string NAMELESS = 'Pas fait : cette demande est arrivée sans identifiant, et l\'accord de la personne ne peut pas s\'y rattacher. Ne la refais pas : dis-lui que ce n\'est pas fait.';

    public const string CONFUSED = 'Pas fait : ce geste ne se distingue pas d\'un autre qui attend déjà l\'accord de la personne. Propose-les un à la fois.';

    private int $gestures = 0;

    private bool $outside = false;

    /** @var list<PendingGesture> */
    private array $pending = [];

    /** @var list<string> */
    private array $made = [];

    /** @var list<string> */
    private array $endedBy = [];

    /** @var array<string, true> */
    private array $approved = [];

    /** @var array<string, list<ContentInterface>> */
    private array $files = [];

    /** @var array<string, array<string, mixed>> */
    private array $produced = [];

    /** @var array<string, ToolConsent>|null */
    private ?array $consents = null;

    /**
     * @param list<string>|null $only    les seuls outils permis à cette réponse ; nul, tous
     * @param CallContext|null  $context la réponse : sa personne, pour les options qu'elle a coupées, et ce que les outils tirent du contexte
     */
    public function __construct(
        private readonly ToolboxInterface $inner,
        private readonly ToolAccess $access,
        private readonly ?array $only = null,
        private readonly ?Features $features = null,
        private readonly ?CallContext $context = null,
        private readonly ?GestureQuota $quota = null,
        private readonly ?Approvals $approvals = null,
        private readonly ?ToolChoices $choices = null,
        private readonly ?Protections $protections = null,
    ) {
    }

    public function getTools(): array
    {
        return array_values(array_map(ContextArguments::hidden(...), array_filter(
            $this->inner->getTools(),
            fn (Tool $tool): bool => $this->permitted($tool)
                && $this->allows($tool)
                && $this->featureAllows($tool->getReference()->getClass())
                && (null === $this->features || $this->features->toolOn($tool->getName()))
                && $this->consentAllows($tool->getName()),
        )));
    }

    /**
     * Si le choix de la personne laisse offrir l'outil : un outil interdit ne l'est jamais, et un
     * outil sur demande ne l'est pas à un réveil, qui n'a personne à qui demander.
     */
    private function consentAllows(string $tool): bool
    {
        return match ($this->consentOf($tool)) {
            ToolConsent::Forbidden => false,
            ToolConsent::Ask => true !== $this->context?->background,
            default => true,
        };
    }

    /**
     * Ce que la personne de la réponse a choisi pour l'outil ; nul sans choix, ou sans personne.
     */
    private function consentOf(string $tool): ?ToolConsent
    {
        $account = $this->context?->account;

        if (null === $this->choices || null === $account) {
            return null;
        }

        $this->consents ??= $this->choices->of($account);

        return $this->consents[$tool] ?? null;
    }

    /**
     * Si la réponse permet cet outil : par son nom, ou, pour un outil distant, par son serveur.
     */
    private function permitted(Tool $tool): bool
    {
        if (null === $this->only || \in_array($tool->getName(), $this->only, true)) {
            return true;
        }

        $server = RemoteTool::serverOf($tool);

        return null !== $server && (\in_array(ToolPlaces::server($server), $this->only, true) || (RemoteTool::added($tool) && \in_array(ToolPlaces::server(ToolPlaces::ADDED), $this->only, true)));
    }

    /**
     * Les droits de la personne connectée ; pour un réveil, ceux qu'elle prête, et seulement aux
     * outils qui lisent.
     */
    private function allows(Tool $tool): bool
    {
        if (true !== $this->context?->background) {
            if (true === $this->context?->away) {
                return null !== $this->context->account
                    && $this->access instanceof LendsRights
                    && $this->access->allowsFor($this->context->account, $tool->getName(), $tool->getReference()->getClass());
            }

            return $this->access->allows($tool->getName(), $tool->getReference()->getClass());
        }

        return $tool->isReadOnly()
            && null !== $this->context->account
            && $this->access instanceof LendsRights
            && $this->access->allowsFor($this->context->account, $tool->getName(), $tool->getReference()->getClass());
    }

    private function featureAllows(string $class): bool
    {
        if (!is_subclass_of($class, NeedsFeature::class)) {
            return true;
        }

        return null !== $this->features && $this->features->enabled($class::feature(), $this->context?->account);
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        $tool = $this->toolOf($toolCall);

        if (null === $tool) {
            throw ToolNotFoundException::notFoundForToolCall($toolCall);
        }

        $class = $tool->getReference()->getClass();
        $server = RemoteTool::serverOf($tool);
        $gesture = is_subclass_of($class, Gesture::class);
        $readOnly = $tool->isReadOnly();
        $outsideAsks = $this->outside && !$readOnly && !is_subclass_of($class, LeavesNoTrace::class) && ($this->protections?->active(Protection::OutsideApproval) ?? true);
        $consent = $this->consentOf($toolCall->getName());
        $usual = $gesture || (null !== $server && !$readOnly);
        $asks = match ($consent) {
            ToolConsent::Ask => true,
            ToolConsent::Always => $outsideAsks,
            default => $usual || $outsideAsks,
        };

        if (null !== $this->approvals && Conclusion::class !== $class) {
            $asks = $this->approvals->needed(new ApprovalQuestion($toolCall->getName(), $toolCall->getArguments(), $class, $gesture, $readOnly, $this->outside, $asks, $this->context ?? new CallContext(), $server, $consent));
        }

        if (ToolConsent::Ask === $consent || (null !== $consent && $outsideAsks)) {
            $asks = true;
        }

        if (($asks || (true === $this->context?->rehearsal && !$readOnly)) && !isset($this->approved[$toolCall->getId()])) {
            $accepted = AcceptedArguments::of($toolCall);

            if (\is_string($accepted)) {
                return new ToolResult($toolCall, $accepted);
            }

            if (!$gesture && null !== $unknown = self::unknownField($tool->getParameters() ?? (null === $server ? self::NO_FIELD : []), $accepted->getArguments())) {
                return new ToolResult($toolCall, \sprintf(self::UNKNOWN_FIELD, Fence::name($unknown)));
            }

            if ('' === $toolCall->getId()) {
                return new ToolResult($toolCall, self::NAMELESS);
            }

            if (\in_array($toolCall->getId(), array_map(static fn (PendingGesture $one): string => $one->id(), $this->pending), true)) {
                return new ToolResult($toolCall, self::CONFUSED);
            }

            if (++$this->gestures > self::GESTURES_PER_ANSWER) {
                return new ToolResult($toolCall, self::TOO_MANY_GESTURES);
            }

            $this->pending[] = new PendingGesture($accepted, match (true) {
                $gesture => strtr($class::describe($accepted->getArguments()), ["\r\n" => "\n", "\r" => "\n"]),
                $outsideAsks => \sprintf(self::OUTSIDE_GESTURE, $this->labelOf($tool), self::readableArguments($accepted)),
                default => \sprintf(self::ASKED_GESTURE, $this->labelOf($tool), self::readableArguments($accepted)),
            }, match (true) {
                !$asks => GestureReason::Rehearsal,
                ToolConsent::Ask === $consent => GestureReason::Consent,
                $outsideAsks && (ToolConsent::Always === $consent || !$usual) => GestureReason::Outside,
                default => GestureReason::Gesture,
            });

            return new ToolResult($toolCall, self::AWAITING_APPROVAL);
        }

        $imposed = ContextArguments::imposed($toolCall, $tool->getReference(), $this->context);

        if (\is_string($imposed)) {
            return new ToolResult($toolCall, $imposed);
        }

        if (null !== $this->quota && !$this->quota->allows($toolCall->getName(), $this->context?->account)) {
            $limit = $this->quota->limitOf($toolCall->getName());

            return new ToolResult($toolCall, \sprintf(self::GESTURE_LIMIT, $toolCall->getName(), $limit['max'] ?? 0, null === ($limit['hours'] ?? null) ? 'par jour' : \sprintf('en %d heures', $limit['hours'])));
        }

        $result = $this->inner->execute($imposed);
        $this->made[] = self::describeCall($toolCall);
        $this->quota?->record($toolCall->getName(), $this->context?->account);

        if ($result->getResult() instanceof ComputedResult) {
            $this->produced[$toolCall->getId()] = $result->getResult()->kept();
            $result = new ToolResult($toolCall, $result->getResult()->told($this->outside), $result->getSources());
        }

        if ($result->getResult() instanceof ReadPage) {
            $this->produced[$toolCall->getId()] = $result->getResult()->kept();
            $result = new ToolResult($toolCall, $result->getResult()->told(), $result->getSources());
        }

        if ($result->getResult() instanceof OutsideText) {
            $result = new ToolResult($toolCall, $result->getResult()->told(), $result->getSources());
            $this->outside = true;
        } elseif (\is_string($result->getResult()) && Fence::framed($result->getResult())) {
            $this->outside = true;
        }

        if ($result->getResult() instanceof ToolFiles) {
            $this->outside = true;
            $this->files[$toolCall->getId()] = $result->getResult()->files;
            $result = new ToolResult($toolCall, $result->getResult()->text, $result->getSources());
        }

        if (is_subclass_of($class, EndsAnswer::class)) {
            $this->endedBy[] = $toolCall->getName();
        }

        return $result;
    }

    /**
     * La réponse a lu un texte venu du dehors : un outil qui n'est pas en lecture seule attend
     * désormais l'accord de la personne, comme un geste, tant que les réglages le veulent.
     */
    public function readOutside(): void
    {
        $this->outside = true;
    }

    /**
     * Le geste suivant s'exécutera sans attendre : la personne l'a accepté.
     */
    public function approve(string $callId): void
    {
        $this->approved[$callId] = true;
    }

    public function hasFiles(): bool
    {
        return [] !== $this->files;
    }

    /**
     * Les fichiers que des outils ont remis au modèle, par l'identifiant de leur appel.
     *
     * @return array<string, list<ContentInterface>>
     */
    public function takeFiles(): array
    {
        [$files, $this->files] = [$this->files, []];

        return $files;
    }

    /**
     * Ce que des outils ont produit pour la personne, sans que le modèle le lise, par l'identifiant de
     * leur appel.
     *
     * @return array<string, array<string, mixed>>
     */
    public function takeProduced(): array
    {
        [$produced, $this->produced] = [$this->produced, []];

        return array_filter($produced);
    }

    public function hasPending(): bool
    {
        return [] !== $this->pending;
    }

    /**
     * @return list<PendingGesture>
     */
    public function takePending(): array
    {
        [$pending, $this->pending] = [$this->pending, []];

        return $pending;
    }

    /**
     * Le nom de l'outil qui a clos la réponse, s'il y en a un.
     */
    public function endedBy(): ?string
    {
        return $this->endedBy[0] ?? null;
    }

    /**
     * Les appels faits, dans l'ordre : leur nom et ce qui leur a été demandé.
     *
     * @return list<string>
     */
    public function made(): array
    {
        return $this->made;
    }

    private function toolOf(ToolCall $toolCall): ?Tool
    {
        foreach ($this->getTools() as $tool) {
            if ($tool->getName() === $toolCall->getName()) {
                return $tool;
            }
        }

        return null;
    }

    private function labelOf(Tool $tool): string
    {
        $class = $tool->getReference()->getClass();

        if (null !== RemoteTool::serverOf($tool)) {
            return RemoteTool::labelOf($tool);
        }

        if (is_subclass_of($class, Labeled::class)) {
            return $class::label();
        }

        return ucfirst(str_replace(['_', '-'], ' ', $tool->getName()));
    }

    /**
     * Un champ que l'outil ignorerait, à quelque profondeur qu'il soit ; nul quand il les connaît tous,
     * ou quand son schéma en admet d'autres que ceux qu'il nomme.
     *
     * @param array<mixed> $schema
     * @param array<mixed> $arguments
     * @param string       $within    le champ qui les porte, suivi d'un point ; vide pour ceux de l'appel
     */
    private static function unknownField(array $schema, array $arguments, string $within = ''): ?string
    {
        $known = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $closed = false === ($schema['additionalProperties'] ?? null) && !isset($schema['patternProperties']);
        $items = ([] === $known || array_is_list($arguments)) && \is_array($schema['items'] ?? null) ? $schema['items'] : null;

        foreach ($arguments as $name => $value) {
            if (null === $items && $closed && !\array_key_exists($name, $known)) {
                return $within.$name;
            }

            $inside = $items ?? $known[$name] ?? null;

            if (\is_array($value) && \is_array($inside) && null !== $unknown = self::unknownField($inside, $value, $within.$name.'.')) {
                return $unknown;
            }
        }

        return null;
    }

    /**
     * Un champ par ligne. Un texte se lit entre guillemets : ceux qu'il porte deviennent des guillemets
     * intérieurs, ses lignes suivantes sont en retrait, une suite d'espaces n'en fait qu'une et une
     * suite de lignes vides aussi, pour qu'il n'imite pas un autre champ ni ne l'éloigne. Un nom de
     * champ qui n'est pas un simple nom se lit de même entre guillemets. Ce qui s'écrit de droite à
     * gauche reste à sa place dans la ligne.
     */
    private static function readableArguments(ToolCall $toolCall): string
    {
        $lines = '';

        foreach ($toolCall->getArguments() as $name => $value) {
            $field = Fence::name((string) $name);
            $plain = $field === (string) $name && 1 === preg_match('/^[A-Za-z0-9_.-]+$/D', $field);
            $lines .= "\n– ".($plain ? $field : '« '.self::inPlace($field).' »').' : '.match (true) {
                \is_string($value) => '« '.implode("\n    ", array_map(self::inPlace(...), explode("\n", self::spaced(strtr($value, ["\r\n" => "\n", "\r" => "\n", "\u{2028}" => "\n", "\u{2029}" => "\n", '«' => '“', '»' => '”']))))).' »',
                \is_bool($value) => $value ? 'oui' : 'non',
                null === $value => 'rien',
                default => self::written($value),
            };
        }

        return $lines;
    }

    private static function spaced(string $text): string
    {
        return preg_replace(['/[^\S\n]+/u', '/\n[ \n]+\n/'], [' ', "\n\n"], $text) ?? $text;
    }

    /**
     * Une valeur composée, telle qu'elle s'écrit en JSON, chaque texte à sa place.
     */
    private static function written(mixed $value): string
    {
        $json = json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);

        if (false === $json) {
            return '…';
        }

        $json = self::spaced($json);

        return preg_replace_callback('/"(?:[^"\\\\]++|\\\\.)*+"/u', static fn (array $text): string => self::inPlace($text[0]), $json) ?? $json;
    }

    /**
     * Une ligne qui porte une écriture de droite à gauche, isolée de ce qui l'entoure.
     */
    private static function inPlace(string $line): string
    {
        return 1 === preg_match('/[\p{Bidi_Class:R}\p{Bidi_Class:AL}\p{Bidi_Class:AN}]/u', $line) ? "\u{2068}".$line."\u{2069}" : $line;
    }

    private static function describeCall(ToolCall $toolCall): string
    {
        return $toolCall->getName().'('.self::argumentsOf($toolCall).')';
    }

    private static function argumentsOf(ToolCall $toolCall): string
    {
        $arguments = json_encode($toolCall->getArguments(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

        return false === $arguments ? '…' : $arguments;
    }
}
