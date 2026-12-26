<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\Trigger;

/**
 * Une application dont le réveil et la discussion partagent un usage, le réveil déclaré d'abord.
 */
final class WakeBeforeAnswerTestTasks implements TaskList
{
    public function tasks(): iterable
    {
        yield new Task(TestPurpose::Chat, [Trigger::cron('*/5 * * * *', 'synapse:wake')], name: 'reveil', label: 'Réveil');
        yield new Task(TestPurpose::Chat, [Trigger::event('synapse_chat_send', 'quand Anne écrit')], name: 'discussion', label: 'Discussion');
    }
}
