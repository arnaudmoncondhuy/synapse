<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\ChoosableTool;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\LendsRights;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use ArnaudMoncondhuy\Synapse\ToolChoice;
use ArnaudMoncondhuy\Synapse\ToolChoices;
use ArnaudMoncondhuy\Synapse\ToolConsent;
use Psr\Clock\ClockInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Comment chaque personne autorise les outils de l'assistant : ce qu'elle a choisi, ce qu'elle peut
 * régler, et le choix qu'elle fait.
 *
 * Une personne règle les outils que ses droits lui ouvrent — ceux de son compte quand
 * l'application les prête ({@see LendsRights}), sinon ceux de la requête en cours —, outils des
 * serveurs MCP distants compris, et parmi eux ceux que l'admin n'a pas coupés. Tant qu'elle n'a rien
 * choisi, un outil fait ce qu'il fait d'habitude : un geste, ou un outil distant que son serveur
 * n'annonce pas en lecture seule, attend l'accord ; les autres se font.
 */
final readonly class ToolConsents
{
    public function __construct(
        private ToolboxInterface $tools,
        private ToolAccess $access,
        private ToolChoices $choices,
        private ClockInterface $clock,
        private ?Features $features = null,
        private ?RunScope $scope = null,
    ) {
    }

    /**
     * Ce que la personne a choisi, par nom d'outil.
     *
     * @return array<string, ToolConsent>
     */
    public function of(string $account): array
    {
        return $this->choices->of($account);
    }

    /**
     * Les outils que la personne peut régler, dans l'ordre de la boîte, avec ce qu'elle a choisi.
     *
     * @return list<ChoosableTool>
     */
    public function choosable(string $account): array
    {
        $chosen = $this->choices->of($account);

        return array_map(static fn (Tool $tool): ChoosableTool => new ChoosableTool(
            $tool->getName(),
            self::labelOf($tool),
            $tool->getDescription(),
            RemoteTool::serverOf($tool),
            $tool->isReadOnly(),
            self::usualOf($tool),
            $chosen[$tool->getName()] ?? null,
        ), $this->toolsOf($account));
    }

    /**
     * Règle un outil pour la personne ; nul lui rend son comportement habituel.
     *
     * @throws \InvalidArgumentException pour un outil que la personne ne peut pas régler
     */
    public function set(string $account, string $tool, ?ToolConsent $consent): void
    {
        if (null === $consent) {
            $this->choices->forget($account, $tool);

            return;
        }

        $names = array_map(static fn (Tool $known): string => $known->getName(), $this->toolsOf($account));

        if (!\in_array($tool, $names, true)) {
            throw new \InvalidArgumentException(\sprintf('L\'outil « %s » ne se règle pas pour ce compte.', $tool));
        }

        $this->choices->choose(new ToolChoice($account, $tool, $consent, \DateTimeImmutable::createFromInterface($this->clock->now())));
    }

    /**
     * Ce qu'un outil fait quand la personne n'a rien choisi, hors d'un texte venu du dehors.
     */
    public static function usualOf(Tool $tool): ToolConsent
    {
        $gesture = is_subclass_of($tool->getReference()->getClass(), Gesture::class);

        return $gesture || (null !== RemoteTool::serverOf($tool) && !$tool->isReadOnly()) ? ToolConsent::Ask : ToolConsent::Always;
    }

    /**
     * @return list<Tool>
     */
    private function toolsOf(string $account): array
    {
        $context = new CallContext(account: $account, away: $this->access instanceof LendsRights);
        $guarded = new GuardedToolbox($this->tools, $this->access, null, $this->features, $context);

        return array_values(null === $this->scope ? $guarded->getTools() : $this->scope->as($context, $guarded->getTools(...)));
    }

    private static function labelOf(Tool $tool): string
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
}
