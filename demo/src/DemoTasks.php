<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\TaskSample;
use ArnaudMoncondhuy\Synapse\TaskShowcase;
use ArnaudMoncondhuy\Synapse\Trigger;
use ArnaudMoncondhuy\Synapse\Turns;

/**
 * Les tâches de l'atelier, telles que l'onglet « Tâches » les montre : ce qui lance chacune, ses
 * tours, et ce qu'elle envoie au modèle.
 */
final class DemoTasks implements TaskList, TaskShowcase
{
    public function tasks(): iterable
    {
        yield new Task(DemoPurpose::Chat, [Trigger::event('message de la personne', 'quand la personne écrit dans la discussion')], Turns::rounds(), about: 'Répond à la personne, avec les outils de l\'atelier et du dossier ouvert.');
        yield new Task(DemoPurpose::Chat, [Trigger::cron('*/5 * * * *', 'synapse:wake', 'le réveil du matin regarde les réparations dès 7 h')], Turns::rounds(), name: 'reveil.matin', label: 'Réveil du matin', about: 'Regarde les réparations en cours et n\'écrit que si l\'une attend.');
        yield new Task(DemoPurpose::Voice, [Trigger::event('bouton Écouter', 'quand la personne fait lire une réponse')], Turns::one());
        yield new Task(DemoPurpose::Image, [Trigger::event('generate_image', 'quand l\'assistant dessine pendant une réponse')], Turns::one());
        yield new Task(DemoPurpose::Search, [Trigger::event('recherche des réparations', 'quand la personne cherche une réparation par le sens')], Turns::upTo(2), about: 'Rend l\'empreinte de chaque fiche de réparation et celle de la recherche, pour ranger les fiches de la plus proche à la plus lointaine.');
    }

    public function show(Task $task): ?TaskSample
    {
        return match ($task->name) {
            'reveil.matin' => new TaskSample(
                sends: 'la liste des réparations en cours, avec leur état et leur date',
                instructions: 'Tu regardes les réparations de l\'atelier. Si l\'une attend une pièce ou le client depuis plus de deux jours, dis-le en une phrase ; sinon réponds « [rien] ».',
                example: 'Le vélo de Mme Durand attend sa chambre à air depuis trois jours.',
            ),
            default => null,
        };
    }
}
