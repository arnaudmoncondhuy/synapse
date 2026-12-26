<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\Trigger;

/**
 * Deux tâches qui appellent le modèle sous le même usage : une réponse et un passage de la nuit.
 */
final class SharedPurposeTestTasks implements TaskList
{
    public function tasks(): iterable
    {
        yield new Task(TestPurpose::Chat, [Trigger::event('App\\Message\\NoteWritten', 'quand la personne écrit une note')], label: 'Répondre');
        yield new Task(TestPurpose::Chat, [Trigger::cron('5 0 * * *', 'app:notes:lire')], name: 'night', label: 'Relire la nuit');
    }
}
