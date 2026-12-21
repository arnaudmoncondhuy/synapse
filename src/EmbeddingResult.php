<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les empreintes rendues pour des textes, dans l'ordre où ils ont été donnés, avec le modèle qui
 * les a calculées et ce qu'elles ont coûté, tous les appels ensemble.
 *
 * Deux empreintes ne se comparent que si le même modèle les a rendues : une application garde le
 * modèle avec chaque empreinte.
 */
final readonly class EmbeddingResult
{
    /**
     * @param non-empty-list<list<float>> $vectors       une empreinte par texte, dans l'ordre reçu
     * @param string                      $model         le nom du modèle chez son fournisseur
     * @param string                      $name          le nom du modèle dans les réglages
     * @param int                         $tokens        les tokens envoyés, comptés par le fournisseur ou, à défaut, estimés
     * @param Money                       $cost          dans la monnaie de la facture du modèle
     * @param Money                       $referenceCost dans la monnaie des plafonds
     * @param int                         $calls         le nombre d'appels faits au fournisseur
     */
    public function __construct(
        public array $vectors,
        public string $model,
        public string $name,
        public int $tokens,
        public Money $cost,
        public Money $referenceCost,
        public int $calls,
    ) {
    }

    /** La longueur de chaque empreinte. */
    public function dimensions(): int
    {
        return \count($this->vectors[0]);
    }
}
