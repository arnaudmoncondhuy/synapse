<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureChoice;
use ArnaudMoncondhuy\Synapse\FeatureChoices;

/**
 * Les interrupteurs des personnes, en mémoire.
 */
final class InMemoryFeatureChoices implements FeatureChoices
{
    /** @var array<string, bool> */
    private array $choices = [];

    public function choiceOf(string $account, Feature $feature): ?bool
    {
        return $this->choices[$account."\0".$feature->value] ?? null;
    }

    public function choose(FeatureChoice $choice): void
    {
        $this->choices[$choice->account."\0".$choice->feature->value] = $choice->enabled;
    }
}
