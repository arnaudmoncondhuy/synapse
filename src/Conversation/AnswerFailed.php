<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

/**
 * Une réponse confiée à un autre processus n'a pas pu se faire, ou pas pu partir : son message
 * est une phrase à montrer telle quelle à la personne.
 */
final class AnswerFailed extends \RuntimeException
{
    public const string BUSY = 'Une réponse se fait déjà dans cette conversation : attendez-la, ou arrêtez-la.';

    public const string GONE = 'L\'assistant n\'a pas pu répondre. Réessayez dans un instant.';

    public const string UNREADABLE = 'Ce passage de la conversation ne peut plus être lu : l\'assistant ne peut pas y répondre. Écrivez-lui un nouveau message.';
}
