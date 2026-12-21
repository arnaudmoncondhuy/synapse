<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'on demande aux morceaux d'un compte : des mots, une empreinte, ou les deux, que le magasin
 * classe chacun de son côté puis fusionne par leurs places.
 */
final readonly class ChunkQuery
{
    /**
     * @param list<string>      $words      les mots, déjà réduits à des lettres et des chiffres ({@see MemoryWords::of()})
     * @param list<float>|null  $vector     l'empreinte de la recherche
     * @param int               $dimensions la longueur d'empreinte qui se compare : le début de chaque empreinte
     * @param list<string>|null $sources    les seules sortes de sources permises ; toutes, sans
     * @param bool              $typed      une recherche pendant la frappe : tous les mots, le dernier pris comme un début de mot
     */
    public function __construct(
        public array $words,
        public ?array $vector = null,
        public int $dimensions = 3072,
        public ?array $sources = null,
        public ?\DateTimeImmutable $since = null,
        public int $limit = 15,
        public bool $typed = false,
    ) {
    }
}
