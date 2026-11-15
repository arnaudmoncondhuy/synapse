<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La demande d'accord nommée n'attend pas de décision.
 */
final class UnknownApproval extends \RuntimeException
{
    public static function of(string $runId, int $request): self
    {
        return new self(\sprintf('La demande d\'accord %d du travail « %s » n\'attend pas de décision : elle n\'existe pas, ou sa décision est déjà rendue.', $request, $runId));
    }
}
