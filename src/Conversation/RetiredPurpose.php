<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation;

/**
 * Un fil garde un usage que l'application ne déclare plus, et elle ne lui en donne pas d'autre :
 * il ne sait pas quel modèle doit répondre.
 */
final class RetiredPurpose extends \RuntimeException
{
    public function __construct(public readonly Conversation $conversation)
    {
        parent::__construct(\sprintf('Le fil « %s » sert l\'usage « %s », que l\'application ne déclare plus : il ne répond que si elle lui donne son usage d\'aujourd\'hui.', $conversation->id, $conversation->purpose));
    }
}
