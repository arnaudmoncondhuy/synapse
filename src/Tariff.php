<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les prix successifs d'un modèle : chacun vaut de sa date jusqu'à la date du suivant.
 *
 * Un appel se paie au prix du jour où il part, si bien que changer un prix ne réécrit pas le
 * coût des appels passés.
 */
final readonly class Tariff
{
    /** @var non-empty-list<Price> */
    public array $prices;

    /**
     * @param list<Price> $prices
     */
    public function __construct(array $prices)
    {
        if ([] === $prices) {
            throw new \InvalidArgumentException('Un tarif compte au moins un prix.');
        }

        usort($prices, static fn (Price $a, Price $b): int => $a->since <=> $b->since);

        for ($i = 1, $count = \count($prices); $i < $count; ++$i) {
            if ($prices[$i]->since == $prices[$i - 1]->since) {
                throw new \InvalidArgumentException(\sprintf('Deux prix commencent le même jour : le %s.', $prices[$i]->since->format('Y-m-d')));
            }
        }

        $this->prices = $prices;
    }

    /**
     * Le prix en vigueur à cette date, ou nul si elle précède le premier prix connu.
     */
    public function at(\DateTimeImmutable $moment): ?Price
    {
        $current = null;

        foreach ($this->prices as $price) {
            if ($price->since > $moment) {
                break;
            }

            $current = $price;
        }

        return $current;
    }
}
