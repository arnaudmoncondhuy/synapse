<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que l'application dit des sources de ses preuves : elle seule sait si une note, un mail ou un
 * message existe encore, ce qu'il dit, et s'il doit encore se confier.
 */
interface EvidenceResolver
{
    /**
     * La preuve qu'une référence désigne, telle que sa source la dit aujourd'hui — son texte sans
     * secret, au besoin raccourci —, ou nulle quand la source n'existe plus, n'appartient pas à ce
     * compte, ne se confie plus (devenue secrète), ou ne prouve rien (un « oui » qui ne dit rien).
     *
     * @throws FactRefused quand la référence est mal formée ; le refus se dit à qui l'a proposée
     */
    public function resolve(string $account, EvidenceReference $reference): ?Evidence;

    /**
     * Vrai quand la source d'une preuve gardée ne doit plus rien laisser sortir — une note devenue
     * secrète — : le fait qui s'y appuie ne se relit plus et ne se trouve plus.
     */
    public function withholds(string $account, Evidence $proof): bool;
}
