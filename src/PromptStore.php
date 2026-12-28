<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où se rangent les versions des consignes modifiées. Il ne juge pas ce qu'on lui confie : c'est
 * le rôle de {@see Editing\PromptEditor}, seul chemin pour enregistrer.
 */
interface PromptStore
{
    /**
     * La dernière version de chaque consigne qui en a une.
     *
     * @return array<string, PromptVersion> par nom de consigne
     */
    public function current(): array;

    public function add(PromptVersion $version): void;

    /**
     * Les versions d'une consigne, de la plus récente à la plus ancienne.
     *
     * @return list<PromptVersion>
     */
    public function history(string $prompt, int $limit = 50): array;
}
