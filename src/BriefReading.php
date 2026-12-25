<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un appel a donné à lire au modèle, morceau par morceau : les morceaux nommés retrouvés dans
 * ce qui est parti, dans l'ordre où ils y paraissent, les signes qu'ils couvrent, et ceux qu'aucun
 * morceau ne couvre. Un morceau logé dans un autre compte dans les deux ; les signes couverts, eux,
 * ne comptent qu'une fois.
 */
final readonly class BriefReading
{
    /**
     * @param list<BriefPiece> $pieces
     */
    public function __construct(
        public array $pieces = [],
        public int $described = 0,
        public int $undescribed = 0,
    ) {
    }

    /**
     * Ajoute des morceaux que personne n'a eu à nommer (ce qu'un outil a rendu, une réponse
     * d'avant, un fichier joint) : leurs signes comptent comme décrits. Un nom déjà là s'additionne.
     */
    public function with(BriefPiece ...$pieces): self
    {
        $kept = [];

        foreach ([...$this->pieces, ...$pieces] as $piece) {
            $earlier = $kept[$piece->name] ?? null;
            $kept[$piece->name] = null === $earlier ? $piece : new BriefPiece(
                $piece->name,
                $earlier->signs + $piece->signs,
                null === $earlier->count && null === $piece->count ? null : ($earlier->count ?? 0) + ($piece->count ?? 0),
            );
        }

        $added = array_sum(array_map(static fn (BriefPiece $piece): int => $piece->signs, $pieces));

        return new self(array_values($kept), $this->described + $added, $this->undescribed);
    }

    public function isEmpty(): bool
    {
        return [] === $this->pieces && 0 === $this->undescribed;
    }

    /**
     * @return array{pieces: list<array{name: string, signs: int, count: ?int}>, described: int, undescribed: int}
     */
    public function toArray(): array
    {
        return [
            'pieces' => array_map(static fn (BriefPiece $piece): array => $piece->toArray(), $this->pieces),
            'described' => $this->described,
            'undescribed' => $this->undescribed,
        ];
    }

    /**
     * Relit ce que le journal a gardé ; nul quand ce n'en est pas.
     */
    public static function fromArray(mixed $stored): ?self
    {
        if (!\is_array($stored) || !\is_array($stored['pieces'] ?? null)) {
            return null;
        }

        $pieces = [];

        foreach ($stored['pieces'] as $piece) {
            if (!\is_array($piece) || !\is_string($piece['name'] ?? null) || !\is_int($piece['signs'] ?? null)) {
                continue;
            }

            $pieces[] = new BriefPiece($piece['name'], $piece['signs'], \is_int($piece['count'] ?? null) ? $piece['count'] : null);
        }

        return new self(
            $pieces,
            \is_int($stored['described'] ?? null) ? $stored['described'] : 0,
            \is_int($stored['undescribed'] ?? null) ? $stored['undescribed'] : 0,
        );
    }
}
