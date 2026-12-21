<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * La réponse en cours, pour les outils qui ont besoin de savoir à quel usage et pour qui ils
 * travaillent. Hors d'une réponse, elle est vide.
 */
final class RunScope
{
    private ?Purpose $purpose = null;

    private ?CallContext $context = null;

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function during(Purpose $purpose, CallContext $context, \Closure $work): mixed
    {
        [$previousPurpose, $previousContext] = [$this->purpose, $this->context];
        [$this->purpose, $this->context] = [$purpose, $context];

        try {
            return $work();
        } finally {
            [$this->purpose, $this->context] = [$previousPurpose, $previousContext];
        }
    }

    /**
     * Le même travail pour une autre personne, l'usage en cours gardé : de quoi lister les outils
     * qu'elle verrait, hors de toute réponse.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function as(CallContext $context, \Closure $work): mixed
    {
        $previous = $this->context;
        $this->context = $context;

        try {
            return $work();
        } finally {
            $this->context = $previous;
        }
    }

    public function purpose(): ?Purpose
    {
        return $this->purpose;
    }

    public function context(): ?CallContext
    {
        return $this->context;
    }
}
