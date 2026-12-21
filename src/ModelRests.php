<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où la porte tient le compte des échecs de suite de chaque modèle, partagé entre les requêtes
 * et les processus qui durent.
 */
interface ModelRests
{
    /**
     * @return array<string, ModelRest> par nom de modèle dans les réglages
     */
    public function all(): array;

    /**
     * Compte un échec de plus, et pose la pause que les réglages donnent à ce compte.
     *
     * @param \Closure(int): ?\DateInterval $pause la pause pour tant d'échecs de suite, ou nulle
     */
    public function failed(string $model, ProviderFailure $reason, \DateTimeImmutable $at, \Closure $pause): ModelRest;

    /**
     * Une réussite efface le compte.
     */
    public function succeeded(string $model): void;

    /**
     * Réserve à un seul appel l'essai d'un modèle dont la pause est finie : vrai pour celui qui
     * l'obtient, qui le garde jusqu'à `$hold` ; faux pour les autres.
     */
    public function claimTrial(string $model, \DateTimeImmutable $now, \DateTimeImmutable $hold): bool;

    /**
     * Met fin à la pause tout de suite : le prochain appel le réessaie.
     */
    public function release(string $model, \DateTimeImmutable $now): void;
}
