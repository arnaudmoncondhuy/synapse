<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\Fact;

/**
 * Ce qu'une relecture a déjà fait, le temps qu'elle se fait.
 *
 * @internal
 */
final class RevisionRun
{
    public int $changes = 0;

    /** @var array<string, true> les faits déjà réunis, qui ne se revoient plus dans la même relecture */
    public array $merged = [];

    /** @var list<array{kept: Fact, gone: list<Fact>}> */
    public array $merges = [];

    /** @var list<Fact> */
    public array $retained = [];

    /** @var list<array{before: Fact, after: Fact}> */
    public array $revised = [];

    /** @var list<Fact> */
    public array $closed = [];

    /** @var list<Fact> */
    public array $filed = [];

    /** @var list<string> */
    public array $refused = [];
}
