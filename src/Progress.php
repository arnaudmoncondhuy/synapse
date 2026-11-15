<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un signe de vie d'un travail, pour qui le suit pendant qu'il tourne.
 *
 * Le fil reste la seule trace : ces signes ne sont pas enregistrés.
 */
final readonly class Progress
{
    /**
     * @param string $detail le morceau de texte, ou le nom de l'outil
     */
    public function __construct(
        public ProgressKind $kind,
        public string $detail,
    ) {
    }
}
