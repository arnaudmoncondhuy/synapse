<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'une personne a choisi pour une fonction laissée à son choix.
 */
final readonly class FeatureChoice
{
    public function __construct(
        public string $account,
        public Feature $feature,
        public bool $enabled,
        public \DateTimeImmutable $chosenAt,
    ) {
    }
}
