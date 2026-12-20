<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un usage dont la tâche a plusieurs étages : trier vite puis réfléchir, répondre vite puis passer
 * la main au modèle qui a les outils, monter de niveau avec le retard.
 *
 * Facultatif : une énumération d'usages qui l'implémente (seul, ou avec `LabelledPurpose` et
 * `NeedsAbilities`) déclare les étages de chacun. Un appel nomme le sien par
 * `CallContext::$stage` ; la porte le sert alors au modèle et avec la réflexion de cet étage, d'après
 * les réglages (`purposes.<usage>.stages.<étage>`), sinon d'après sa déclaration. Les besoins de
 * l'usage valent pour chacun de ses étages. Un appel qui ne nomme pas d'étage est servi comme
 * l'usage, et un usage sans étage déclaré n'en a qu'un : rien ne change.
 */
interface StagedPurpose extends Purpose
{
    /**
     * Les étages de cet usage, dans l'ordre où ils servent. Une liste vide : un seul étage, l'usage.
     *
     * @return list<Stage>
     */
    public function stages(): array;
}
