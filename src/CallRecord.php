<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une ligne du journal : un appel au modèle, ce qu'il a consommé et ce qu'il a coûté.
 *
 * Le coût s'écrit deux fois : dans la monnaie de la facture, pour se confronter à elle, et dans
 * la monnaie de référence de l'application, au taux du jour de l'appel, pour s'additionner aux
 * autres et se comparer aux plafonds.
 */
final class CallRecord
{
    public function __construct(
        public readonly string $id,
        public readonly string $purpose,
        public readonly Role $role,
        public readonly string $model,
        public readonly ?string $region,
        public readonly \DateTimeImmutable $startedAt,
        public readonly int $durationMs,
        public readonly Outcome $outcome,
        public readonly int $inputTokens,
        public readonly int $cacheReadTokens,
        public readonly int $cacheWriteTokens,
        public readonly int $outputTokens,
        public readonly int $thinkingTokens,
        public readonly int $searches,
        public readonly int $costMicros,
        public readonly Currency $currency,
        public readonly int $referenceCostMicros,
        public readonly Currency $referenceCurrency,
        public readonly ?string $error,
        public readonly ?string $account,
        public readonly ?string $subject,
        public readonly ?string $run,
        public readonly ?string $stage = null,
    ) {
    }

    public function usage(): Usage
    {
        return new Usage($this->inputTokens, $this->cacheReadTokens, $this->cacheWriteTokens, $this->outputTokens, $this->thinkingTokens, $this->searches);
    }

    public function cost(): Money
    {
        return new Money($this->costMicros, $this->currency);
    }

    public function referenceCost(): Money
    {
        return new Money($this->referenceCostMicros, $this->referenceCurrency);
    }
}
