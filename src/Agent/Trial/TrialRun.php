<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Trial;

use ArnaudMoncondhuy\Synapse\Money;

/**
 * Un cas joué une fois, par un modèle : ce qui s'écarte de l'attendu, et ce que le passage a coûté.
 */
final readonly class TrialRun
{
    /**
     * @param string|null  $model le modèle essayé, ou nul pour celui que les réglages donnent
     * @param list<string> $gaps  ce qui s'écarte de l'attendu ; vide quand tout va
     * @param list<string> $tools les outils appelés ou en attente d'accord, dans l'ordre
     */
    public function __construct(
        public string $case,
        public ?string $model,
        public array $gaps,
        public Money $cost,
        public string $answer,
        public array $tools,
    ) {
    }

    public function passed(): bool
    {
        return [] === $this->gaps;
    }
}
