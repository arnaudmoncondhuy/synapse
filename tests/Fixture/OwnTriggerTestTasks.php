<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\Trigger;

/**
 * Une application qui déclare, avec sa propre phrase, une page que le paquet connaît déjà ; son
 * autre tâche n'en dit rien.
 */
final class OwnTriggerTestTasks implements TaskList
{
    public function tasks(): iterable
    {
        yield new Task(TestPurpose::Chat, [Trigger::event('synapse_chat_send', 'quand Anne parle, à toute heure')]);
        yield new Task(TestPurpose::Sorting);
    }
}
