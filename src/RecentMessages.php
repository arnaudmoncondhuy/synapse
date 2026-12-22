<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Des {@see Conversations} qui savent lire la fin d'un fil sans lire le reste : un fil principal ne
 * se vide jamais, et l'application de téléphone relit sa fin pendant chaque réponse.
 *
 * Facultatif : des conversations gardées autrement, sans cette interface, se lisent en entier puis
 * se coupent.
 */
interface RecentMessages
{
    /**
     * Les derniers messages du fil, dans l'ordre du fil, sans le contenu de leurs pièces jointes.
     *
     * @param int $limit le nombre de messages à lire, au moins 1
     *
     * @return list<ConversationMessage>
     */
    public function lastMessages(string $conversation, int $limit): array;
}
