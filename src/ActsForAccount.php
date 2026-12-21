<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * L'application fait passer un travail de fond dans le contexte d'une personne : un réveil, un
 * mot gardé qui sonne, une tâche posée par l'assistant. Hors de toute requête, rien ne dit à
 * l'application pour qui elle lit et écrit ; ce crochet le lui dit, autour de chaque passage.
 *
 * Facultatif : une application en déclare un service sous le nom de cette interface. Sans lui, le
 * travail passe tel quel.
 */
interface ActsForAccount
{
    /**
     * Fait ce travail pour cette personne, et rend ce qu'il rend.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(string $account, callable $work): mixed;
}
