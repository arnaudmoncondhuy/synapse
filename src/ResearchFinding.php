<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'une recherche sur internet a trouvé, ou pourquoi elle n'est pas partie.
 *
 * Une recherche refusée n'a rien envoyé à personne : ni modèle, ni tokens, ni journal.
 */
final readonly class ResearchFinding
{
    /**
     * @param string|null     $summary  ce que disent les pages, en quelques phrases ; nul quand elles ne répondent pas clairement
     * @param list<WebSource> $sources  les pages citées, parmi celles que le moteur a vraiment rendues
     * @param list<string>    $searches les recherches que le fournisseur a lancées
     * @param string          $model    le modèle qui a cherché, sous le nom de son fournisseur ; vide pour un refus
     * @param string|null     $refusal  pourquoi la recherche n'est pas partie ; nul quand elle est partie
     */
    public function __construct(
        public ?string $summary,
        public array $sources = [],
        public array $searches = [],
        public string $model = '',
        public int $inputTokens = 0,
        public int $cachedTokens = 0,
        public int $outputTokens = 0,
        public ?string $refusal = null,
    ) {
    }

    public static function refused(string $reason): self
    {
        return new self(null, refusal: $reason);
    }

    public function isRefused(): bool
    {
        return null !== $this->refusal;
    }

    public function found(): bool
    {
        return null !== $this->summary;
    }
}
