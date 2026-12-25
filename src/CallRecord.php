<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une ligne du journal : un appel au modèle, ce qu'il a consommé et ce qu'il a coûté.
 *
 * Le coût s'écrit deux fois : dans la monnaie de la facture, pour se confronter à elle, et dans
 * la monnaie de référence de l'application, au taux du jour de l'appel, pour s'additionner aux
 * autres et se comparer aux plafonds.
 *
 * L'origine dit ce qui a lancé l'appel ({@see Origin}) ; les outils, ceux que l'appel avait sous
 * la main et ceux que le modèle a demandés, par leur nom. Un appel sans outils n'en garde aucune
 * liste. Ce qu'il a donné à lire se garde morceau par morceau, par leur nom et leur taille, jamais
 * leur texte ({@see BriefReading}).
 */
final class CallRecord
{
    /**
     * @param list<string>|null $toolsOffered les outils offerts au modèle, nul quand l'appel n'en offrait aucun
     * @param list<string>|null $toolsCalled  les outils que le modèle a demandés, dans l'ordre, nul quand l'appel n'en offrait aucun
     * @param array<mixed>|null $brief        ce qu'il a donné à lire ({@see BriefReading::toArray()}), nul quand l'application ne nomme rien
     */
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
        public readonly ?string $origin = null,
        public readonly ?string $originCase = null,
        public readonly ?string $originParent = null,
        public readonly ?array $toolsOffered = null,
        public readonly ?array $toolsCalled = null,
        public readonly ?array $brief = null,
    ) {
    }

    /**
     * Ce que l'appel a donné à lire, ou nul quand le journal n'en garde rien.
     */
    public function reading(): ?BriefReading
    {
        return BriefReading::fromArray($this->brief);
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
