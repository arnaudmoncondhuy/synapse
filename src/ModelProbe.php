<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui essaie un modèle à la demande de l'écran des réglages, par une question d'un mot. Par
 * défaut, la porte ; une application dont le site n'a pas les clés des fournisseurs peut fournir la
 * sienne, qui demande l'essai au programme qui les a.
 */
interface ModelProbe
{
    /**
     * @return ?string nul quand le modèle a répondu ; sinon, ce qui l'en a empêché, montré tel quel à l'écran
     *
     * @throws \Throwable quand l'essai n'a pas pu se faire
     */
    public function probe(string $model): ?string;
}
