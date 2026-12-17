<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La monnaie dans laquelle l'application tient ses plafonds, et le taux qui y ramène les autres.
 *
 * Le taux est réglé une fois, dans la configuration. Il ne sert qu'à additionner des dépenses de
 * monnaies différentes pour les comparer à un plafond : le coût d'un appel, lui, reste écrit dans
 * la monnaie de sa facture.
 */
final readonly class Exchange
{
    /**
     * @param array<string, float> $rates pour chaque autre monnaie, par son code, ce que vaut une
     *                                    unité dans la monnaie de référence
     */
    public function __construct(
        public Currency $reference,
        private array $rates = [],
    ) {
        foreach ($rates as $code => $rate) {
            if ($rate <= 0) {
                throw new \InvalidArgumentException(\sprintf('Le taux de %s doit être positif.', $code));
            }
        }
    }

    public function knows(Currency $currency): bool
    {
        return $currency === $this->reference || isset($this->rates[$currency->value]);
    }

    public function toReference(Money $money): Money
    {
        if ($money->currency === $this->reference) {
            return $money;
        }

        $rate = $this->rates[$money->currency->value]
            ?? throw new \LogicException(\sprintf('Aucun taux ne ramène %s en %s.', $money->currency->value, $this->reference->value));

        return new Money((int) round($money->micros * $rate), $this->reference);
    }
}
