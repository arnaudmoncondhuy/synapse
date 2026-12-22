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
     * arrêtée, fil principal. Ses messages ne changent pas.
     */
    public function update(Conversation $conversation): void;

    public function find(string $id): ?Conversation;

    /**
     * Fait ce changement seul dans ce fil : un autre processus qui le demande au même moment attend
     * qu'il soit fini, puis lit le fil tel qu'il le laisse. Deux messages écrits à la fois ne
     * prennent donc jamais la même place, et aucun n'efface l'autre.
     *
     * Un changement qui échoue ne laisse rien. Il est court : ni modèle ni réseau n'y attendent. Il
     * peut en contenir un autre, sur le même fil.
     *
     * @template T
     *
     * @param \Closure(): T $change
     *
     * @return T
     */
    public function locked(string $conversation, \Closure $change): mixed;

    /**
     * Le fil principal du compte, hors de la corbeille ; nul quand il n'en a pas.
     */
    public function main(?string $account): ?Conversation;

    /**
     * Un message, quel que soit son fil, sans le contenu de ses pièces jointes ; nul quand aucun
     * message ne porte cet identifiant.
     */
    public function message(string $id): ?ConversationMessage;

    /**
     * Les messages de tous les fils d'un compte qui répondent à la recherche, d'un seul appel, sans
     * le contenu de leurs pièces jointes, rangés comme elle le demande.
     *
     * @param string|null $account le compte à qui sont les fils ; nul, les fils sans compte
     *
     * @return list<ConversationMessage>
     */
    public function findMessages(?string $account, MessageQuery $query): array;

    /**
     * Les fils d'un compte qui répondent à la recherche, sur toutes ses fiches à la fois, rangés
     * comme elle le demande.
     *
     * @param string|null $account le compte à qui sont les fils ; nul, les fils sans compte
     *
     * @return list<Conversation>
     */
    public function findConversations(?string $account, ConversationQuery $query): array;

    /**
     * Remplace les données jointes d'un message — vides, il n'en a plus —, sans le déplacer ni
     * toucher à son contenu, à ses pièces jointes ni aux autres messages du fil : une réponse peut
     * s'écrire dans le fil au même moment.
     *
     * @param array<mixed> $data
     *
     * @return bool faux quand aucun message ne porte cet identifiant
     */
    public function replaceData(string $message, array $data): bool;

    /**
     * Pose ces clés dans le contenu d'un message, à la place des leurs ; une clé nulle s'en va. Le
     * reste du message, ses pièces jointes et ses données ne changent pas.
     *
     * @param array<string, mixed> $marks
     *
     * @return bool faux quand aucun message ne porte cet identifiant
     */
    public function annotate(string $message, array $marks): bool;

    /**
     * Les fils d'un compte sur un sujet, du plus récemment actif au plus ancien, hors corbeille.
     *
     * @param string|null $subject la fiche dont ils parlent ; nul, ceux qui ne parlent d'aucune
     *
     * @return list<Conversation>
     */
    public function latest(?string $account, ?string $subject = null, int $limit = 50): array;

    /**
     * Les fils d'un compte sur un sujet dont le titre ou un message contient ces mots, du plus
     * récemment actif au plus ancien, hors corbeille. Sans mots, tous ses fils sur ce sujet.
     *
     * @param string|null $subject la fiche dont ils parlent ; nul, ceux qui ne parlent d'aucune
     * @param bool        $trashed ceux de la corbeille, au lieu des autres
     *
     * @return list<Conversation>
     */
    public function search(?string $account, ?string $subject, string $words, int $limit = 50, int $offset = 0, bool $trashed = false): array;

    /**
     * Les messages du fil, dans l'ordre, à partir d'une place.
     *
     * @param bool $files avec le contenu des pièces jointes ; sans lui, une pièce jointe ne garde
     *                    que son nom et son type, ce qui suffit pour la montrer
     *
     * @return list<ConversationMessage>
     */
    public function messages(string $conversation, int $from = 0, bool $files = true): array;

    /**
     * Une pièce jointe du fil, désignée par son message et sa place dans ce message.
     */
    public function attachment(string $conversation, string $message, int $place): ?ConversationAttachment;

    /**
     * Remplace les messages du fil à partir d'une place par ceux-ci : ce qui suivait disparaît, et
     * les pièces jointes avec.
     *
     * @param list<ConversationMessage> $messages
     */
    public function replaceFrom(string $conversation, int $position, array $messages): void;

    /**
     * Efface le fil, ses messages et leurs pièces jointes.
     */
    public function remove(string $conversation): void;
}
