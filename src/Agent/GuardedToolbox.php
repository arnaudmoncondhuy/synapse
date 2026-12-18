<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\ToolAccess;
use Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Les outils d'une réponse, tels que la personne a le droit de s'en servir.
 *
 * Un outil interdit, ou que la réponse ne permet pas, n'est pas montré au modèle, et il est refusé
 * s'il est demandé quand même, comme un outil qui n'existe pas : la réponse continue. Un geste ne s'exécute pas : il attend l'accord de la personne.
 * Chaque appel fait est relevé, pour qu'une réponse arrêtée dise exactement ce qui a été fait.
 * Les fichiers qu'un outil remet au modèle se mettent de côté : la boucle ne sait en transmettre
 * que le texte, et c'est l'assistant qui les rend au modèle. Un texte venu du dehors part dans son
 * cadre.
 */
final class GuardedToolbox implements ToolboxInterface
{
    public const string AWAITING_APPROVAL = 'Ce geste attend l\'accord de la personne : il n\'a pas encore été fait.';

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

    /**
     * @param list<string>|null $only les seuls outils permis à cette réponse ; nul, tous
     */
    public function __construct(
        private readonly ToolboxInterface $inner,
        private readonly ToolAccess $access,
        private readonly ?array $only = null,
    ) {
    }

    public function getTools(): array
    {
        return array_values(array_filter(
            $this->inner->getTools(),
            fn (Tool $tool): bool => (null === $this->only || \in_array($tool->getName(), $this->only, true))
                && $this->access->allows($tool->getName(), $tool->getReference()->getClass()),
        ));
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        $class = $this->classOf($toolCall);

        if (null === $class) {
            throw ToolNotFoundException::notFoundForToolCall($toolCall);
        }

        if (is_subclass_of($class, Gesture::class) && !isset($this->approved[$toolCall->getId()])) {
            $this->pending[] = new PendingGesture($toolCall, $class::describe($toolCall->getArguments()));

            return new ToolResult($toolCall, self::AWAITING_APPROVAL);
        }

        $result = $this->inner->execute($toolCall);
        $this->made[] = self::describeCall($toolCall);

        if ($result->getResult() instanceof OutsideText) {
            $result = new ToolResult($toolCall, $result->getResult()->told(), $result->getSources());
        }

        if ($result->getResult() instanceof ToolFiles) {
            $this->files[$toolCall->getId()] = $result->getResult()->files;
            $result = new ToolResult($toolCall, $result->getResult()->text, $result->getSources());
        }

        if (is_subclass_of($class, EndsAnswer::class)) {
            $this->endedBy[] = $toolCall->getName();
        }

        return $result;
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

    private function classOf(ToolCall $toolCall): ?string
    {
        foreach ($this->getTools() as $tool) {
            if ($tool->getName() === $toolCall->getName()) {
                return $tool->getReference()->getClass();
            }
        }

        return null;
    }

    private static function describeCall(ToolCall $toolCall): string
    {
        $arguments = json_encode($toolCall->getArguments(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

        return $toolCall->getName().'('.(false === $arguments ? '…' : $arguments).')';
    }
}
