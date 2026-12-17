<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que coûte un modèle à partir d'une date, par million de tokens, dans la monnaie de sa
 * facture.
 *
 * C'est le plein tarif qui s'écrit ici, celui qui figure en coût sur la facture, et non un prix
 * remisé. Un modèle servi depuis une zone majorée a son propre prix, déjà majoré.
 */
final readonly class Price
{
    /**
     * @param float      $input      pour un million de tokens envoyés, ni lus ni écrits dans le cache
     * @param float      $cacheRead  pour un million de tokens servis par le cache
     * @param float      $cacheWrite pour un million de tokens écrits dans le cache
     * @param float      $output     pour un million de tokens écrits par le modèle
     * @param float|null $thinking   pour un million de tokens de réflexion ; nul, ils se paient au
     *                               prix de la sortie
     * @param float      $search     pour mille recherches sur internet faites par le fournisseur
     */
    public function __construct(
        public \DateTimeImmutable $since,
        public Currency $currency,
        public float $input,
        public float $cacheRead,
        public float $cacheWrite,
        public float $output,
        public ?float $thinking = null,
        public float $search = 0.0,
    ) {
        foreach ([$input, $cacheRead, $cacheWrite, $output, $thinking ?? 0.0, $search] as $price) {
            if ($price < 0) {
                throw new \InvalidArgumentException('Un prix ne peut pas être négatif.');
            }
        }
    }

    public function cost(Usage $usage): Money
    {
        $micros = $usage->input * $this->input
            + $usage->cacheRead * $this->cacheRead
            + $usage->cacheWrite * $this->cacheWrite
            + $usage->output * $this->output
            + $usage->thinking * ($this->thinking ?? $this->output)
            + $usage->searches * $this->search * 1000;

        return new Money((int) round($micros), $this->currency);
    }
}
