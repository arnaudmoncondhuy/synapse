<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\ModelRest;
use ArnaudMoncondhuy\Synapse\ModelRests;
use ArnaudMoncondhuy\Synapse\ProviderFailure;

/**
 * Les comptes d'échecs en mémoire, pour les tests d'une application.
 */
final class InMemoryModelRests implements ModelRests
{
    /** @var array<string, ModelRest> */
    private array $rests = [];

    public function all(): array
    {
        return $this->rests;
    }

    public function failed(string $model, ProviderFailure $reason, \DateTimeImmutable $at, \Closure $pause): ModelRest
    {
        $failures = ($this->rests[$model]->failures ?? 0) + 1;
        $interval = $pause($failures);

        return $this->rests[$model] = new ModelRest($model, $failures, $reason, $at, null === $interval ? null : $at->add($interval));
    }

    public function succeeded(string $model): void
    {
        unset($this->rests[$model]);
    }

    public function claimTrial(string $model, \DateTimeImmutable $now, \DateTimeImmutable $hold): bool
    {
        $rest = $this->rests[$model] ?? null;

        if (null === $rest || null === $rest->until || $rest->until > $now) {
            return false;
        }

        $this->rests[$model] = new ModelRest($model, $rest->failures, $rest->reason, $rest->lastFailedAt, $hold);

        return true;
    }

    public function release(string $model, \DateTimeImmutable $now): void
    {
        $rest = $this->rests[$model] ?? null;

        if (null !== $rest && null !== $rest->until) {
            $this->rests[$model] = new ModelRest($model, $rest->failures, $rest->reason, $rest->lastFailedAt, $now);
        }
    }
}
