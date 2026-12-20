<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\Trigger;
use ArnaudMoncondhuy\Synapse\Turns;

/**
 * Les tâches d'une application dont certaines ont plusieurs étages.
 */
final class StagedTestTasks implements TaskList
{
    public function tasks(): iterable
    {
        yield new Task(StagedTestPurpose::Chat, [Trigger::event('message de la personne', 'quand Jarvis lit un PDF')], Turns::rounds());
        yield new Task(StagedTestPurpose::Wake, [Trigger::cron('*/5 * * * *', 'app:jarvis:reveiller')], Turns::upTo(8));
        yield new Task(StagedTestPurpose::Care, [Trigger::cron('0 * * * *', 'app:notes:soigner')], Turns::one());
        yield new Task(StagedTestPurpose::Voice, [Trigger::event('bouton Écouter', 'quand la personne fait lire une réponse')], Turns::one());
    }
}
