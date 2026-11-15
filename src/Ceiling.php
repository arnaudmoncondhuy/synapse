<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un travail a le droit de dépenser avant de s'arrêter.
 *
 * Les trois plafonds sont obligatoires : un travail sans borne n'existe pas.
 */
final readonly class Ceiling
{
    /**
     * @param int $costMicros le coût, en millionièmes de dollar
     * @param int $steps      le nombre d'appels au modèle
     * @param int $seconds    la durée
     */
    public function __construct(
        public int $costMicros,
        public int $steps,
        public int $seconds,
    ) {
        if ($costMicros <= 0 || $steps <= 0 || $seconds <= 0) {
            throw new \InvalidArgumentException('Un plafond de coût, de pas ou de durée doit être strictement positif.');
        }
    }

    /**
     * Le plafond qu'un travail a atteint, ou rien s'il lui reste de la marge.
     */
    public function reachedBy(Run $run, \DateTimeImmutable $now): ?Limit
    {
        if ($run->steps >= $this->steps) {
            return Limit::Steps;
        }

        if ($run->costMicros >= $this->costMicros) {
            return Limit::Cost;
        }

        if (null !== $run->startedAt && $now->getTimestamp() - $run->startedAt->getTimestamp() >= $this->seconds) {
            return Limit::Duration;
        }

        return null;
    }
}
