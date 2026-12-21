<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un morceau trouvé dans la mémoire : d'où il vient, ce qu'il dit, et comment il a été trouvé.
 */
final readonly class MemoryHit
{
    /**
     * @param float  $score   sa place dans le classement mêlé : plus haut, mieux
     * @param ?float $near    sa distance de sens à la recherche, plus petite plus proche ; nulle quand trouvé par les mots seuls
     * @param bool   $byWords vrai quand ses mots ont répondu
     */
    public function __construct(
        public string $source,
        public string $sourceId,
        public int $part,
        public \DateTimeImmutable $at,
        public string $title,
        public string $text,
        public float $score,
        public ?float $near = null,
        public bool $byWords = false,
    ) {
    }

    /** Ce qui désigne la chose trouvée, tous morceaux confondus. */
    public function thing(): string
    {
        return $this->source.'|'.$this->sourceId;
    }
}
