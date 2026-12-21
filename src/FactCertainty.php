<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * À quel point un fait est sûr, d'après ses preuves.
 */
enum FactCertainty: string
{
    case Sure = 'sure';
    case Probable = 'probable';
    case Hypothesis = 'hypothesis';

    /** De la moins sûre à la plus sûre : une simple piste vaut 0. */
    public function weight(): int
    {
        return match ($this) {
            self::Hypothesis => 0,
            self::Probable => 1,
            self::Sure => 2,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Sure => 'sûr',
            self::Probable => 'probable',
            self::Hypothesis => 'simple piste',
        };
    }
}
