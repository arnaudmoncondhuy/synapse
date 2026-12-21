<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Pour quel compte l'application agit en ce moment, quand un appel ne le dit pas.
 *
 * Une application qui en déclare un service sous le nom de cette interface le voit lu par la porte
 * et par la recherche sur internet : un appel sans compte prend le sien, pour le journal, le frein
 * d'une personne, ses gestes comptés et ses noms privés. Un compte donné par l'appel passe avant.
 */
interface ActingAccount
{
    /**
     * L'identifiant du compte pour lequel l'application agit, ou nul quand elle n'agit pour
     * personne (une tâche de fond, une commande).
     */
    public function actingId(): ?string;
}
