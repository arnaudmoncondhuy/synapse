<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La façon dont une famille de modèles entend un niveau de réflexion.
 *
 * Le niveau se traduit en réglages du fournisseur au montage de l'application, et non à chaque
 * appel : les deux méthodes sont donc statiques, et ne dépendent que de leurs arguments.
 */
interface ThinkingDialect
{
    /**
     * Vrai quand ce dialecte sait parler au modèle de ce nom.
     */
    public static function speaksTo(string $model): bool;

    /**
     * Les réglages à passer au fournisseur pour ce niveau, fusionnés avec ceux du cran.
     *
     * @return array<string, mixed>
     */
    public static function optionsFor(Thinking $level): array;
}
