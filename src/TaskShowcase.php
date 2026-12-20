<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Montre, pour l'onglet « Tâches », ce qu'une tâche envoie au modèle. L'application le construit
 * comme elle veut — depuis son code, une vraie donnée, ce qu'elle a gardé du dernier envoi — : le
 * paquet ne garde rien. Un service qui l'implémente se range seul ; le premier qui répond l'emporte.
 */
interface TaskShowcase
{
    /**
     * Ce que la tâche envoie, ou nul quand ce service n'en dit rien.
     */
    public function show(Task $task): ?TaskSample;
}
