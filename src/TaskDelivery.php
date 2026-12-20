<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Prévient la personne de ce qu'une tâche posée par l'assistant vient de lui écrire : une
 * notification, un message ailleurs. Le texte est déjà dans sa conversation ; ce service ne fait
 * que le signaler. Facultatif : un service qui l'implémente se range seul.
 */
interface TaskDelivery
{
    public function deliver(ScheduledTask $task, string $text, Conversation $conversation, Initiative $initiative): void;
}
