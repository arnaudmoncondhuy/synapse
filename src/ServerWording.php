<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que l'application change aux consignes du serveur MCP et aux fiches de méthode au moment de
 * les donner : des mots remplacés — le nom qu'une personne a choisi pour l'assistant, par exemple
 * — et une précision ajoutée après la liste des fiches.
 *
 * Une application en déclare un service sous le nom de cette interface. Sans lui, consignes et
 * fiches partent telles qu'elles sont écrites.
 */
interface ServerWording
{
    /**
     * @return array<string, string> ce qui remplace chaque mot, par le mot remplacé (« %assistant% » => « Nestor »)
     */
    public function words(): array;

    /**
     * Ce que les consignes du serveur MCP disent en plus, après la liste des fiches ; vide pour rien.
     */
    public function addendum(): string;
}
