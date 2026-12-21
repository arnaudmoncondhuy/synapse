<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'une main prêtée à un réveil rend : ce que le modèle en apprend et, quand le geste est fait,
 * la phrase qui le dit à la personne.
 */
final readonly class HandResult
{
    /**
     * @param string      $told ce que le modèle lit en retour : fait, ou pourquoi c'est refusé
     * @param string|null $done la phrase qui dit à la personne ce qui a été fait ; nulle : rien n'a été fait
     */
    public function __construct(
        public string $told,
        public ?string $done = null,
    ) {
    }
}
