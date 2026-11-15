<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use Symfony\AI\Platform\Tool\Tool;

/**
 * La règle d'accord d'un agent : lesquels de ses gestes attendent une personne, et combien de temps.
 *
 * L'outil dit son effet, l'agent dit sa règle : le même outil peut agir seul dans une
 * conversation et se proposer dans une tâche que personne ne regarde.
 */
final readonly class ApprovalRule
{
    /**
     * @param int $seconds le temps laissé à la décision ; passé ce délai, le travail est annulé
     */
    public function __construct(
        public ApprovalScope $scope,
        public int $seconds = 0,
    ) {
        if (ApprovalScope::Nothing !== $scope && $seconds <= 0) {
            throw new \InvalidArgumentException('Une règle d\'accord dit combien de temps la décision peut attendre.');
        }
    }

    public static function nothing(): self
    {
        return new self(ApprovalScope::Nothing);
    }

    /**
     * Vrai quand cet outil ne part qu'après la décision d'une personne.
     */
    public function covers(Tool $tool): bool
    {
        return match ($this->scope) {
            ApprovalScope::Nothing => false,
            ApprovalScope::Destructive => !$tool->isReadOnly() && $tool->isDestructive(),
            ApprovalScope::Writes => !$tool->isReadOnly(),
        };
    }
}
