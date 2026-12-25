<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un morceau de ce qu'un appel a donné à lire au modèle, tel que le journal le garde : son nom, sa
 * taille en signes, et le nombre d'éléments qu'il porte (douze notes, trois lieux) quand
 * l'application l'a dit. Jamais son texte.
 */
final readonly class BriefPiece
{
    public function __construct(
        public string $name,
        public int $signs,
        public ?int $count = null,
    ) {
    }

    /**
     * @return array{name: string, signs: int, count: ?int}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'signs' => $this->signs, 'count' => $this->count];
    }
}
