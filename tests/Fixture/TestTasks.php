<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\TaskSample;
use ArnaudMoncondhuy\Synapse\TaskShowcase;
use ArnaudMoncondhuy\Synapse\Trigger;
use ArnaudMoncondhuy\Synapse\Turns;

/**
 * Les tâches d'une application d'essai : le tri de chaque nuit lancé par la crontab, qui écrit le
 * thème des notes et envoie deux messages à la suite, la discussion lancée par l'un d'eux, et ce que
 * le tri envoie au modèle.
 */
final class TestTasks implements TaskList, TaskShowcase
{
    public function tasks(): iterable
    {
        yield new Task(TestPurpose::Sorting, [Trigger::cron('5 0 * * *', 'app:notes:lire', 'les notes restées sans lecture repartent')], Turns::one(), label: 'Tri des notes', about: 'Range chaque note qui arrive.', launches: ['App\\Message\\NoteWritten', 'App\\Message\\Forgotten'], writes: ['le thème de la note']);
        yield new Task(TestPurpose::Chat, [Trigger::event('App\\Message\\NoteWritten', 'quand la personne écrit une note')], Turns::upTo(6));
    }

    public function show(Task $task): ?TaskSample
    {
        return TestPurpose::Sorting === $task->purpose ? new TaskSample(sends: 'le texte de la note', instructions: 'Range cette note dans un thème.', format: '{"theme": "…"}') : null;
    }
}
