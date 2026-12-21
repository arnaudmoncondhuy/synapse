<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le relevé des gestes faits que les réglages bornent (`ceilings.gestures`).
 */
interface Gestures
{
    public function add(GestureMade $gesture): void;

    /**
     * Combien de fois ce geste a été fait pour ce compte depuis ce moment ; un compte nul compte
     * les gestes faits pour personne.
     */
    public function countSince(string $gesture, ?string $account, \DateTimeImmutable $since): int;

    /**
     * Combien de fois ce geste a été fait depuis ce moment, par compte ; les gestes faits pour
     * personne se rangent sous une clé vide.
     *
     * @return array<string, int>
     */
    public function countsSince(string $gesture, \DateTimeImmutable $since): array;
}
