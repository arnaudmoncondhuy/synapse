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
     * La consigne de l'appel qui cherche : écrite par le paquet, sans rien de l'application ni de
     * la personne, elle n'est pas jugée par le filtre de la porte. Le message qui la suit ne porte
     * que la question puis la recherche, déjà jugées.
     */
    public const string INSTRUCTION = <<<'TXT'
        Tu cherches sur internet une information publique : comparer des offres, trouver un tarif, un horaire, une démarche. Le message qui suit donne, en premier, ce qu'il faut trouver, puis, après une ligne vide, la recherche proposée. Fais la recherche proposée, ou une meilleure, puis réponds dans « summary » en quelques phrases courtes, en français : l'essentiel de ce que disent les pages (les offres et leurs prix, l'horaire, le tarif), daté si les pages le sont, sans conseiller d'acheter ni de souscrire. Dans « sources », les adresses des pages qui le disent. Si les pages trouvées ne répondent pas clairement, « summary » vaut null : mieux vaut ne rien dire que deviner.
        TXT;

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
