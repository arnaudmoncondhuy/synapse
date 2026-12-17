<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le relevé de ce qui a manqué au modèle, à relire pour savoir quel outil ajouter.
 */
interface MissingReports
{
    public function add(MissingReport $report): void;

    /**
     * Les signalements, du plus récent au plus ancien.
     *
     * @return list<MissingReport>
     */
    public function latest(int $limit = 50): array;
}
