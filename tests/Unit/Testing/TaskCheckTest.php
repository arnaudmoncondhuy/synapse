<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Testing;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\Testing\TaskCheck;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Trigger;
use PHPUnit\Framework\TestCase;

/**
 * Une application vérifie que ses tâches déclarées collent à sa crontab et à ses messages.
 */
final class TaskCheckTest extends TestCase
{
    private const string CRONTAB = <<<'CRON'
        # Chaque nuit, les notes repartent à la lecture.
        5 0 * * * cd /app && php bin/console app:notes:lire

        */5 * * * * cd /app && php bin/console app:jarvis:reveiller
        50 3 * * * cd /app && php bin/console cache:pool:prune
        CRON;

    public function testDeclarationsThatMatchTheCrontabLeaveNothingToSay(): void
    {
        $tasks = [
            new Task(TestPurpose::Sorting, [Trigger::cron('5 0 * * *', 'app:notes:lire')]),
            new Task(TestPurpose::Chat, [Trigger::cron('*/5 * * * *', 'app:jarvis:reveiller'), Trigger::event('App\\Message\\PlaceChanged', 'quand la personne change de lieu')]),
        ];

        self::assertSame([], TaskCheck::againstCrontab($tasks, self::CRONTAB, withoutAi: ['cache:pool:prune']));
    }

    public function testEachGapWithTheCrontabIsSaid(): void
    {
        $tasks = [
            new Task(TestPurpose::Sorting, [Trigger::cron('0 1 * * *', 'app:notes:lire')]),
            new Task(TestPurpose::Research, [Trigger::cron('0 7 * * *', 'app:veille')]),
        ];

        self::assertSame([
            'La tâche « sorting » dit que « app:notes:lire » passe à « 0 1 * * * », mais la crontab la lance à « 5 0 * * * ».',
            'La tâche « research » dit que la crontab lance « app:veille » (0 7 * * *), mais aucune ligne ne le fait.',
            '« app:inconnue » est dite sans IA, mais aucune ligne de la crontab ne la lance.',
            'La ligne « */5 * * * * cd /app && php bin/console app:jarvis:reveiller » de la crontab ne lance aucune tâche déclarée : déclarez sa tâche, ou dites sa commande sans IA.',
        ], TaskCheck::againstCrontab($tasks, self::CRONTAB, withoutAi: ['cache:pool:prune', 'app:inconnue']));
    }

    public function testACommandIsFoundWholeAndNotInsideALongerOne(): void
    {
        $tasks = [new Task(TestPurpose::Sorting, [Trigger::cron('5 0 * * *', 'app:notes')])];

        self::assertContains('La tâche « sorting » dit que la crontab lance « app:notes » (5 0 * * *), mais aucune ligne ne le fait.', TaskCheck::againstCrontab($tasks, self::CRONTAB, withoutAi: ['cache:pool:prune', 'app:jarvis:reveiller']));
    }

    public function testATaskPassedByTheBundleMustLeaveTheCrontab(): void
    {
        $tasks = [new Task(TestPurpose::Sorting, [Trigger::cron('5 0 * * *', 'app:notes:lire')])];

        self::assertSame(
            ['La tâche « sorting » passe par synapse:tasks:run : la ligne « 5 0 * * * cd /app && php bin/console app:notes:lire » de la crontab la ferait passer une seconde fois.'],
            TaskCheck::againstCrontab($tasks, self::CRONTAB, withoutAi: ['cache:pool:prune', 'app:jarvis:reveiller'], runners: ['sorting']),
        );
    }

    public function testEachMessageOfTheApplicationIsDeclaredOrSaidWithoutAi(): void
    {
        $tasks = [new Task(TestPurpose::Chat, [Trigger::event(self::class, 'quand la personne écrit'), Trigger::event('App\\Message\\Gone', 'jamais')])];

        self::assertSame([
            'La tâche « chat » est lancée par « App\\Message\\Gone », une classe qui n\'existe pas.',
            'Le message « App\\Message\\Other » ne lance aucune tâche déclarée : déclarez sa tâche, ou dites-le sans IA.',
            'Le message « App\\Message\\Old » est dit sans IA, mais l\'application ne l\'a pas.',
        ], TaskCheck::againstMessages($tasks, [self::class, 'App\\Message\\Other', 'App\\Message\\Ping'], withoutAi: ['App\\Message\\Ping', 'App\\Message\\Old']));
    }
}
