<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un usage qui porte un nom lisible : « Lire une note » pour `note_reading`.
 *
 * Facultatif : une énumération d'usages qui l'implémente à la place de `Purpose` voit ses usages
 * nommés ainsi dans les pages de suivi, la page de consommation de chaque personne et le rapport de
 * la console, la valeur restant à côté pour s'y retrouver. Sans lui, la valeur s'affiche seule.
 */
interface LabelledPurpose extends Purpose
{
    /**
     * Le nom de l'usage tel qu'une personne le lit, sans rien connaître du code.
     */
    public function label(): string;
}
