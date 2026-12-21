<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le fournisseur a répondu, mais pas ce qui était demandé : pas une empreinte par texte, ou des
 * empreintes d'une autre longueur que celle que l'application attend. La réponse arrivée se paie
 * et s'écrit au journal comme illisible.
 */
final class EmbeddingMismatch extends \RuntimeException
{
    public static function count(string $model, int $expected, int $received): self
    {
        return new self(\sprintf('Le modèle « %s » a rendu %d empreinte(s) pour %d texte(s) : il en faut une par texte.', $model, $received, $expected));
    }

    public static function length(string $model, int $expected, int $received): self
    {
        return new self(\sprintf('Le modèle « %s » a rendu une empreinte de %d nombres, alors que l\'application en attend %d.', $model, $received, $expected));
    }
}
