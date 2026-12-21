<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\ToolChoice;
use ArnaudMoncondhuy\Synapse\ToolChoices;
use ArnaudMoncondhuy\Synapse\ToolConsent;

/**
 * Les choix des personnes pour les outils, en mémoire.
 */
final class InMemoryToolChoices implements ToolChoices
{
    /** @var array<string, array<string, ToolConsent>> */
    private array $choices = [];

    public function of(string $account): array
    {
        return $this->choices[$account] ?? [];
    }

    public function choose(ToolChoice $choice): void
    {
        $this->choices[$choice->account][$choice->tool] = $choice->consent;
    }

    public function forget(string $account, string $tool): void
    {
        unset($this->choices[$account][$tool]);
    }
}
