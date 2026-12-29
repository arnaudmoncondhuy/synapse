<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Prompt;
use ArnaudMoncondhuy\Synapse\PromptList;
use ArnaudMoncondhuy\Synapse\PromptVariable;
use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\TaskSample;
use ArnaudMoncondhuy\Synapse\TaskShowcase;
use ArnaudMoncondhuy\Synapse\Trigger;
use ArnaudMoncondhuy\Synapse\Turns;

/**
 * Les tâches de l'atelier, telles que l'onglet « Tâches » les montre : ce qui lance chacune, ses
 * tours, ce qu'elle envoie au modèle, et les consignes qui s'y modifient.
 */
final class DemoTasks implements PromptList, TaskList, TaskShowcase
{
    public function tasks(): iterable
    {
        yield new Task(DemoPurpose::Chat, [
            Trigger::event('synapse_chat_send', 'quand la personne écrit à l\'assistant'),
            Trigger::event('synapse_chat_decide', 'quand un accord est donné ou refusé, sous un geste que l\'assistant propose'),
            Trigger::event('synapse_chat_retry', 'quand la personne relance une réponse, par « Réessayer »'),
        ], Turns::rounds(), about: 'Répond à la personne, avec les outils de l\'atelier et du dossier ouvert.');
        yield new Task(DemoPurpose::Chat, [Trigger::cron('*/5 * * * *', 'synapse:wake', 'le réveil du matin regarde les réparations dès 7 h')], Turns::rounds(), name: 'reveil.matin', label: 'Réveil du matin', about: 'Regarde les réparations en cours et n\'écrit que si l\'une attend.');
        yield new Task(DemoPurpose::Voice, [Trigger::event('synapse_chat_speech', 'quand une réponse se lit à voix haute, dans une conversation parlée')], Turns::one());
        yield new Task(DemoPurpose::Image, [Trigger::event('synapse_chat_send', 'quand l\'assistant dessine une image, pendant sa réponse')], Turns::one());
        yield new Task(DemoPurpose::Search, [Trigger::event('demo_repairs', 'quand la personne cherche par le sens, dans la page des réparations')], Turns::upTo(2), about: 'Rend l\'empreinte de chaque fiche de réparation et celle de la recherche, pour ranger les fiches de la plus proche à la plus lointaine.');
    }

    public function prompts(): iterable
    {
        yield new Prompt(
            'assistant',
            'Consigne de l\'assistant',
            <<<'TXT'
                Tu es l'assistant de {{ atelier }}, un réparateur d'électroménager du pays de Bray.
                Tu aides le réparateur à suivre ses réparations, ses rendez-vous et ses devis.

                Réponds court et concret, en français.
                Quand on te demande un geste, comme classer une réparation avec close_record, appelle son outil sans redemander : l'écran demande lui-même l'accord de la personne.
                TXT,
            DemoPurpose::Chat,
            variables: [new PromptVariable('atelier', 'le nom de l\'atelier', Workshop::NAME)],
            keeps: ['close_record'],
            tasks: [DemoPurpose::Chat->value],
            advice: 'posez une question à l\'assistant, puis demandez-lui de classer une réparation.',
        );
        yield new Prompt(
            'assistant.dossier',
            'Rappel de la réparation ouverte',
            'La conversation porte sur la réparation {{ reference }}.',
            DemoPurpose::Chat,
            when: 'quand la conversation s\'ouvre depuis la fiche d\'une réparation',
            variables: [new PromptVariable('reference', 'le numéro de la réparation', 'R-2026-031')],
            tasks: [DemoPurpose::Chat->value],
        );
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
