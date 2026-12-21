<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation;
use Symfony\AI\Platform\Message\MessageBag;

/**
 * Ce que l'application fait de la conversation juste avant qu'elle parte au modèle : masquer ce
 * qui ne doit pas sortir, ajouter du contexte à la consigne, encadrer l'historique comme une
 * donnée ({@see Preparing} en offre les gestes courants).
 *
 * Le fil gardé ne change pas : seul ce qui part est préparé, à chaque réponse, reprise et
 * relance comprises. La conversation rendue garde le même nombre de messages, dans le même ordre
 * — un message peut changer de contenu, pas disparaître ni s'ajouter —, la consigne exceptée,
 * qui peut s'ajouter ou changer. Une application en déclare un service sous le nom de cette
 * interface.
 */
interface ChatPreparation
{
    public function prepare(Conversation $conversation, MessageBag $messages): MessageBag;
}
