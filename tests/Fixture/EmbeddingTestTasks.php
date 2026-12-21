<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\Trigger;
use ArnaudMoncondhuy\Synapse\Turns;

/**
 * Les tâches d'une application qui range sa mémoire par le sens.
 */
final class EmbeddingTestTasks implements TaskList
{
    public function tasks(): iterable
    {
        yield new Task(EmbeddingPurpose::Memory, [Trigger::cron('15 3 * * *', 'app:memoire:ranger')], Turns::upTo(4));
    }
}
