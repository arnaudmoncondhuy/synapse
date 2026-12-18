<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Un outil qui écrit, mais ne change rien de ce que l'application garde pour ses personnes : un
 * signalement relu par l'admin, une image montrée dans le fil. Il reste permis à une réponse qui
 * a lu un texte venu du dehors.
 */
interface LeavesNoTrace
{
}
