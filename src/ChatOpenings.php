<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les pistes qu'une application propose pour commencer une discussion. Facultatif : sans ce
 * service, une discussion vide ne montre que sa phrase d'accueil.
 */
interface ChatOpenings
{
    /**
     * Les pistes de ce sujet — nul, la page sans fiche —, trois ou quatre au plus pour rester un
     * choix d'un coup d'œil.
     *
     * @return list<ChatOpening>
     */
    public function openings(?string $subject): array;
}
