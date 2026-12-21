<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui confie une réponse à un autre processus que la requête de la personne — un worker.
 *
 * Avec elle, la fenêtre de discussion et l'API mobile ne répondent plus pendant la requête : elles
 * gardent le message, confient la réponse, et suivent le fil jusqu'à ce qu'elle y soit écrite. Le
 * paquet en livre une sur Symfony Messenger (`synapse.answer_queue: messenger`) ; l'autre côté
 * appelle `Conversation\Chat::answerQueued()`.
 */
interface AnswerQueue
{
    public function queue(AnswerRequest $request): void;
}
