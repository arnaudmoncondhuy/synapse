<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La seule question que le paquet pose sur les droits : la personne de la requête en cours
 * peut-elle se servir de cet outil ?
 *
 * Un outil qu'elle ne peut pas utiliser n'est pas montré au modèle, et il est refusé s'il est
 * demandé quand même. Le paquet livre une réponse fondée sur {@see ToolPermission} ; une
 * application qui tient ses droits autrement branche la sienne.
 */
interface ToolAccess
{
    /**
     * @param string $tool  le nom de l'outil, tel que le modèle le voit
     * @param string $class la classe qui le porte
     */
    public function allows(string $tool, string $class): bool;
}
