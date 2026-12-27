<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * L'application décide quels appels d'outils attendent l'accord de la personne.
 *
 * Le paquet pose la question pour chaque appel, avec ce qu'il ferait de lui-même : un geste
 * attend, et, après un texte venu du dehors, tout outil qui n'est pas en lecture seule, tant que les
 * réglages le veulent ({@see Protection::OutsideApproval}). La réponse
 * de l'application remplace la sienne — elle peut demander l'accord pour un outil qui n'est pas un
 * geste, ou laisser faire un geste sans le demander. Une répétition (le banc d'essai) n'exécute
 * jamais un outil qui laisse une trace, quoi qu'elle dise.
 *
 * Les arguments sont ceux que le modèle a écrits, signes invisibles compris : une règle qui dépend de
 * leur valeur les compare à une liste de valeurs permises, et demande l'accord pour toute autre.
 *
 * Une application en déclare un service sous le nom de cette interface.
 */
interface Approvals
{
    public function needed(ApprovalQuestion $question): bool;
}
