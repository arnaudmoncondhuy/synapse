<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\TaskRunner;

/**
 * L'exécutant d'une tâche des tâches d'essai, qui ne fait rien.
 */
final class TestTaskRunner implements TaskRunner
{
    public function task(): string
    {
        return 'sorting';
    }

    public function run(\DateTimeImmutable $slot): void
    {
    }
}
