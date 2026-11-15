<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un outil qui sait dire en clair le geste qu'on lui demande.
 *
 * La personne qui doit accorder un geste lit cette phrase : les arguments d'un outil sont
 * souvent des identifiants, qui ne lui disent rien. La phrase se compose sous l'identité de
 * l'acteur du travail, avec ses droits.
 */
interface DescribesGesture
{
    /**
     * @param string               $tool      le nom de l'outil appelé, pour une classe qui en déclare plusieurs
     * @param array<string, mixed> $arguments les arguments de l'appel, sous le nom des paramètres de l'outil
     *
     * @return string le geste, en une phrase qu'une personne comprend sans connaître l'outil
     */
    public function describeGesture(string $tool, array $arguments): string;
}
