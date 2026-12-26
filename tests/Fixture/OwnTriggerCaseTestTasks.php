<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\Trigger;

/**
 * Une application qui distingue les cas d'une page du paquet, et n'en déclare qu'un.
 */
final class OwnTriggerCaseTestTasks implements TaskList
{
    public function tasks(): iterable
    {
        yield new Task(TestPurpose::Chat, [Trigger::event('synapse_chat_send', 'quand Anne écrit, au clavier', 'tape')]);
    }
}
