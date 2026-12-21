<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Wake;

/**
 * Ce que la réflexion d'un réveil a rendu : sa décision, telle que le modèle l'a écrite, et ce que
 * les mains prêtées ont fait.
 *
 * @internal
 */
final readonly class Thought
{
    /**
     * @param array<mixed>|null $decision ce que « decide » a reçu ; nul quand la réflexion n'a pas décidé
     * @param list<string>      $made     une phrase par geste fait
     */
    public function __construct(
        public ?array $decision,
        public array $made,
    ) {
    }
}
