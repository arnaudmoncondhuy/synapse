<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * L'identité en place ne peut pas rendre cette décision. La demande d'accord reste en attente.
 */
final class ApprovalNotAllowed extends \RuntimeException
{
    public static function nobody(): self
    {
        return new self('Une décision se rend au nom de quelqu\'un : aucune identité n\'est en place.');
    }

    public static function because(string $tool, string $refusal): self
    {
        return new self(\sprintf('L\'outil « %s » ne peut pas être accordé par cette identité : %s.', $tool, $refusal));
    }
}
