<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que l'application sait du sujet d'un fil, et donne d'office à l'agent avec chaque demande.
 *
 * Ce sont des faits que l'application calcule, pas que le modèle devine : la fiche de la
 * personne, l'état du dossier. Ils sont lus sous l'identité de l'acteur, avec ses droits, au
 * moment où la demande est posée, et enregistrés avec elle.
 */
interface Briefing
{
    /**
     * @return ?string le contexte, en texte ; rien quand il n'y a rien à dire de ce fil
     */
    public function about(Thread $thread, Actor $actor): ?string;
}
