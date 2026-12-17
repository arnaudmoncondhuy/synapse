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

    public function purpose(): ?Purpose
    {
        return $this->purpose;
    }

    public function context(): ?CallContext
    {
        return $this->context;
    }
}
