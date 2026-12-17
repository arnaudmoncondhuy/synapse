<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * L'endroit où les conversations et leurs messages se gardent.
 */
interface Conversations
{
    public function add(Conversation $conversation): void;

    /**
     * Remplace ce que le fil sait de lui-même : titre, activité, corbeille, résumé, étape, réponse
     * arrêtée. Ses messages ne changent pas.
     */
    public function update(Conversation $conversation): void;

    public function find(string $id): ?Conversation;

    /**
     * Les fils d'un compte, du plus récemment actif au plus ancien, hors corbeille.
     *
     * @param string|null $subject seulement ceux qui portent sur cette fiche
     *
     * @return list<Conversation>
     */
    public function latest(?string $account, ?string $subject = null, int $limit = 50): array;

    /**
     * Les messages du fil, dans l'ordre, à partir d'une place.
     *
     * @return list<ConversationMessage>
     */
    public function messages(string $conversation, int $from = 0): array;

    /**
     * Remplace les messages du fil à partir d'une place par ceux-ci : ce qui suivait disparaît.
     *
     * @param list<ConversationMessage> $messages
     */
    public function replaceFrom(string $conversation, int $position, array $messages): void;

    /**
     * Efface le fil et ses messages.
     */
    public function remove(string $conversation): void;
}
