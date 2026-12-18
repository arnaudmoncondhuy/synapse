<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les droits d'une personne qui n'est pas là : ceux qu'un réveil emprunte pour travailler à
 * son nom. Un {@see ToolAccess} qui ne sait pas les dire laisse les réveils sans outil.
 */
interface LendsRights
{
    /**
     * @param string $account le compte au nom duquel le réveil travaille
     * @param string $tool    le nom de l'outil, tel que le modèle le voit
     * @param string $class   la classe qui le porte
     */
    public function allowsFor(string $account, string $tool, string $class): bool;
}
