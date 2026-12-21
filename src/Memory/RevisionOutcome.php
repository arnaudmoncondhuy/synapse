<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\Fact;

/**
 * Ce qu'une relecture a changé, pour le journal de l'application, et ce qu'elle a écarté, avec la
 * raison.
 */
final readonly class RevisionOutcome
{
    /**
     * @param list<Fact>                                $retained les faits neufs
     * @param list<array{before: Fact, after: Fact}>    $revised  les faits revus ou réécrits
     * @param list<Fact>                                $closed   les faits retirés, déjà fermés
     * @param list<array{kept: Fact, gone: list<Fact>}> $merged   chaque réunion : le fait qui reste, ceux qui sont partis (fermés)
     * @param list<Fact>                                $filed    les faits rangés sous un autre sujet
     * @param list<string>                              $refused  ce qui n'a pas été appliqué, et pourquoi
     */
    public function __construct(
        public array $retained = [],
        public array $revised = [],
        public array $closed = [],
        public array $merged = [],
        public array $filed = [],
        public array $refused = [],
    ) {
    }

    /** Les changements que la relecture a coûtés : un par fait revu ou retiré, un par fait parti dans une réunion. */
    public function changes(): int
    {
        return \count($this->revised) + \count($this->closed) + array_sum(array_map(static fn (array $merge): int => \count($merge['gone']), $this->merged));
    }
}
