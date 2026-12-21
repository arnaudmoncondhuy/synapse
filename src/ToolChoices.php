<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où se rangent les choix des personnes pour les outils de l'assistant.
 */
interface ToolChoices
{
    /**
     * Ce que la personne a choisi, par nom d'outil ; un outil absent garde son comportement
     * habituel.
     *
     * @return array<string, ToolConsent>
     */
    public function of(string $account): array;

    public function choose(ToolChoice $choice): void;

    /**
     * Rend à l'outil son comportement habituel pour la personne.
     */
    public function forget(string $account, string $tool): void;
}
