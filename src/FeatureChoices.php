<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où se rangent les interrupteurs des personnes.
 */
interface FeatureChoices
{
    /**
     * Ce que la personne a choisi ; nul tant qu'elle n'a rien choisi.
     */
    public function choiceOf(string $account, Feature $feature): ?bool;

    public function choose(FeatureChoice $choice): void;
}
