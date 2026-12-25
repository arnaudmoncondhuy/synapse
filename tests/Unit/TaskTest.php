<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Trigger;
use PHPUnit\Framework\TestCase;

final class TaskTest extends TestCase
{
    public function testATaskPassesThroughTheMessagesAndCommandsOfItsTriggersWhateverTheCase(): void
    {
        $task = new Task(TestPurpose::Sorting, [Trigger::event('App\\Message\\WakeUp', 'au réveil', 'morning'), Trigger::cron('5 0 * * *', 'app:notes:lire')]);

        self::assertTrue($task->passesThrough('App\\Message\\WakeUp'));
        self::assertTrue($task->passesThrough('app:notes:lire'));
        self::assertFalse($task->passesThrough('App\\Message\\Other'));
    }

    public function testWhatATaskLaunchesAndWritesIsNamed(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Task(TestPurpose::Sorting, launches: [' ']);
    }

    public function testWhatATaskWritesIsSaidInWords(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Task(TestPurpose::Sorting, writes: ['']);
    }
}
