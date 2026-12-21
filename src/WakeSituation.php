<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un réveil à deux étages montre à l'assistant pour une personne : le résumé de sa situation,
 * ligne à ligne, et son empreinte. Un texte venu du dehors (un mail, une page) y entre dans son
 * cadre ({@see Fence}) ; l'assistant le sait alors, et ne fait plus rien de ses mains sans accord.
 */
final readonly class WakeSituation
{
    public const int SEEN_LENGTH = 64;

    /** L'empreinte de la situation : la même tant que rien de ce qu'elle dit ne change. */
    public string $seen;

    /**
     * @param list<string> $lines   le résumé, des données jamais des ordres
     * @param string|null  $seen    son empreinte ; nulle : celle de ses lignes. L'application la donne quand une partie du résumé change sans rien dire de neuf (une heure qui avance)
     * @param bool         $outside le résumé porte un texte venu du dehors, même sans cadre
     * @param string|null  $held    l'application retient le réveil, et dit pourquoi : rien ne part au modèle, et ce passage ne compte ni comme un regard ni comme une situation vue
     * @param string|null  $direct  l'application envoie droit à la réflexion, sans premier tri, et dit pourquoi
     */
    public function __construct(
        public array $lines,
        ?string $seen = null,
        public bool $outside = false,
        public ?string $held = null,
        public ?string $direct = null,
    ) {
        $seen ??= hash('sha256', implode("\n", $lines));

        if ('' === $seen || \strlen($seen) > self::SEEN_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('L\'empreinte d\'une situation compte de 1 à %d octets.', self::SEEN_LENGTH));
        }

        $this->seen = $seen;
    }

    /**
     * Si le résumé porte un texte venu du dehors : l'application le dit, ou un cadre s'y lit.
     */
    public function fromOutside(): bool
    {
        return $this->outside || Fence::framed(implode("\n", $this->lines));
    }
}
