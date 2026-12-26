<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\QuotaRetry;

/**
 * Les pauses d'un appel dont le quota est atteint : celles qu'il a prises, tous modèles ensemble, et
 * celle qui va suivre l'essai qui vient d'échouer.
 *
 * @internal
 */
final class QuotaWaits
{
    /** La pause qui précède le prochain essai du même modèle, en secondes ; nulle quand il n'y en a pas. */
    public private(set) ?float $next = null;

    private ?int $model = null;

    private int $tried = 0;

    private float $waited = 0.0;

    /**
     * @param bool $watched si une personne attend la réponse
     */
    public function __construct(
        private readonly QuotaRetry $retry,
        private readonly bool $watched,
    ) {
    }

    /**
     * Un essai part, sur le modèle de ce rang.
     */
    public function on(int $model): void
    {
        $this->tried = $this->model === $model ? $this->tried : 0;
        $this->model = $model;
        $this->next = null;
    }

    /**
     * L'essai a trouvé le quota atteint : vrai quand une pause puis un nouvel essai vont suivre.
     *
     * @param ?float $asked ce que le fournisseur demande d'attendre, en secondes
     */
    public function reached(?float $asked): bool
    {
        $this->next = $this->retry->nextPause($this->tried, $this->waited, $asked, $this->watched);

        if (null === $this->next) {
            return false;
        }

        ++$this->tried;
        $this->waited += $this->next;

        return true;
    }
}
