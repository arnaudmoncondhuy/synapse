<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\MissingReport;
use ArnaudMoncondhuy\Synapse\MissingReports;

/**
 * Des signalements gardés en mémoire, pour les tests d'une application.
 */
final class InMemoryMissingReports implements MissingReports
{
    /** @var list<MissingReport> */
    private array $reports = [];

    public function add(MissingReport $report): void
    {
        $this->reports[] = $report;
    }

    public function latest(int $limit = 50): array
    {
        return \array_slice(array_reverse($this->reports), 0, max(0, $limit));
    }
}
