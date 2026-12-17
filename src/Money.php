<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un montant, en millionièmes de sa monnaie.
 *
 * Un prix d'un dollar par million de tokens vaut un millionième de dollar par token : en
 * comptant en millionièmes, le coût d'un appel est un entier, et la somme de mille appels ne
 * dérive pas d'un arrondi à l'autre.
 */
final readonly class Money
{
    public function __construct(
        public int $micros,
        public Currency $currency,
    ) {
    }

    public static function zero(Currency $currency): self
    {
        return new self(0, $currency);
    }

    /**
     * Un montant écrit en unités : `Money::of(3.0, Currency::Usd)` vaut trois dollars.
     */
    public static function of(float $amount, Currency $currency): self
    {
        return new self((int) round($amount * 1_000_000), $currency);
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->micros + $other->micros, $this->currency);
    }

    public function isAtLeast(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->micros >= $other->micros;
    }

    public function amount(): float
    {
        return $this->micros / 1_000_000;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new \LogicException(\sprintf('Deux montants en %s et en %s ne s\'additionnent qu\'après conversion.', $this->currency->value, $other->currency->value));
        }
    }
}
