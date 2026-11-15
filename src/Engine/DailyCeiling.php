<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

/**
 * Ce qu'un agent a le droit de lancer et de dépenser en une journée.
 *
 * Un agent de fond se déclenche tout seul : sans ce plafond, une rafale d'événements lancerait
 * autant de travaux, et rien ne l'arrêterait.
 */
final readonly class DailyCeiling
{
    /**
     * @param int $runs       le nombre de travaux lancés dans la journée
     * @param int $costMicros leur coût, en millionièmes de dollar
     */
    public function __construct(
        public int $runs,
        public int $costMicros,
    ) {
        if ($runs <= 0 || $costMicros <= 0) {
            throw new \InvalidArgumentException('Un plafond du jour doit être strictement positif.');
        }
    }

    public function isReachedBy(int $runs, int $costMicros): bool
    {
        return $runs >= $this->runs || $costMicros >= $this->costMicros;
    }
}
