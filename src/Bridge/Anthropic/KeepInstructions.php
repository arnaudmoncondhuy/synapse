<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Anthropic;

use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Message\MessageBag;

/**
 * Fait garder en cache la consigne à part, quand un appel à Claude demande que son début se garde
 * ({@see \ArnaudMoncondhuy\Synapse\Gateway\Gateway::CACHED}).
 *
 * La marque posée à la racine de l'appel tombe après le dernier message : elle sert d'une étape à
 * l'autre d'une même réponse, mais un message nouveau change ce qui la précède, et rien ne se relit.
 * Une seconde marque, au bout de la consigne, garde les outils et la consigne pour le message
 * suivant. Elle n'ajoute rien au prix d'écriture.
 *
 * La consigne passe par les options, dans la forme que reçoit l'API : le pont de Symfony AI les
 * envoie telles quelles, alors qu'il n'écrirait qu'un texte sans marque.
 */
final class KeepInstructions
{
    /** Après tout autre écouteur de l'envoi : ceux-ci lisent encore la consigne à sa place. */
    public const int PRIORITY = -1024;

    public function __invoke(InvocationEvent $event): void
    {
        $messages = $event->getInput();
        $options = $event->getOptions();
        $mark = $options['cache_control'] ?? null;

        if (!$event->getModel() instanceof Claude || !$messages instanceof MessageBag || !\is_array($mark) || isset($options['system'])) {
            return;
        }

        $instructions = $messages->getSystemMessage()?->getContent();

        if (!\is_string($instructions) || '' === trim($instructions)) {
            return;
        }

        $event->setInput($messages->withoutSystemMessage());
        $event->setOptions([...$options, 'system' => [['type' => 'text', 'text' => $instructions, 'cache_control' => $mark]]]);
    }
}
