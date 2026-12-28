<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les consignes que l'application laisse modifier dans les pages de suivi. Un service qui
 * l'implémente se range seul.
 */
interface PromptList
{
    /**
     * @return iterable<Prompt> dans l'ordre où elles partent
     */
    public function prompts(): iterable;
}
