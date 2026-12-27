<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\MessageRole;

/**
 * Ce que pèse l'historique d'un fil, et ce qu'il faut en résumer ou en laisser tomber pour qu'il
 * tienne.
 *
 * Le poids s'estime d'après la longueur des textes ; une pièce jointe compte pour un poids fixe, et
 * un fichier produit par un calcul pour rien : le modèle n'en relit que le nom.
 */
final class HistoryBudget
{
    /** Au-delà, les messages anciens se résument ; faute de résumé, ils tombent. */
    public const int LIMIT = 32_000;

    /** Ce que pèsent au plus les messages gardés tels quels, une fois les anciens résumés. */
    public const int KEPT = 16_000;

    /** Combien de caractères font un token, en moyenne. */
    public const float CHARACTERS_PER_TOKEN = 3.5;

    /** Ce que pèse une pièce jointe. */
    public const int ATTACHMENT = 1_000;

    public static function tokensOf(string $text): int
    {
        return (int) ceil(mb_strlen($text) / self::CHARACTERS_PER_TOKEN);
    }

    public static function weightOfMessage(ConversationMessage $message): int
    {
        $parts = $message->content['parts'] ?? [];
        $attachments = MessageRole::User === $message->role && \is_array($parts) ? \count(array_filter($parts, static fn (mixed $part): bool => \is_array($part) && 'text' !== ($part['type'] ?? null))) : 0;
        $rest = $message->content;
        // Ce qui ne part pas au modèle ne pèse pas : les données de l'application, la voix gardée.
        unset($rest['parts'], $rest['data'], $rest['voice'], $rest['spoken'], $rest['dictated'], $rest[ConversationMessage::PAGE]);

        return self::tokensOf(MessageCodec::readable($message->role, $message->content).json_encode($rest, \JSON_UNESCAPED_UNICODE)) + $attachments * self::ATTACHMENT;
    }

    /**
     * @param list<ConversationMessage> $messages
     */
    public static function weightOf(array $messages): int
    {
        return array_sum(array_map(self::weightOfMessage(...), $messages));
    }

    /**
     * Combien de messages, parmi les plus anciens, doivent se résumer. Aucun tant que tout tient
     * dans la limite.
     *
     * Au-delà, assez pour que le reste tienne dans {@see self::KEPT} et commence par un message de
     * la personne : un fil qui repartirait sur une réponse de l'assistant, ou sur la réponse d'un
     * outil, ferait lire au modèle une réponse à une question qu'il ne voit plus.
     *
     * @param list<ConversationMessage> $messages du plus ancien au plus récent
     */
    public static function toSummarize(array $messages): int
    {
        if (self::weightOf($messages) <= self::LIMIT) {
            return 0;
        }

        $first = \count($messages);
        $weight = 0;

        while ($first > 0 && $weight + self::weightOfMessage($messages[$first - 1]) <= self::KEPT) {
            --$first;
            $weight += self::weightOfMessage($messages[$first]);
        }

        while ($first < \count($messages) && MessageRole::User !== $messages[$first]->role) {
            ++$first;
        }

        // Ce que la personne vient de dire ne se résume jamais, si long soit-il.
        return min($first, self::lastFromPerson($messages) ?? 0);
    }

    /**
     * Les messages qui tiennent dans la limite, du plus ancien au plus récent, et si des messages
     * plus anciens ont dû tomber.
     *
     * On remonte du plus récent au plus ancien : ce qui vient d'être dit compte plus que ce qui a
     * été dit il y a une heure. Le reste commence toujours par un message de la personne.
     *
     * @param list<ConversationMessage> $messages
     *
     * @return array{list<ConversationMessage>, bool}
     */
    public static function within(array $messages): array
    {
        $first = \count($messages);
        $weight = 0;

        while ($first > 0 && $weight + self::weightOfMessage($messages[$first - 1]) <= self::LIMIT) {
            --$first;
            $weight += self::weightOfMessage($messages[$first]);
        }

        if (0 === $first) {
            return [$messages, false];
        }

        $cut = $first;

        while ($cut < \count($messages) && MessageRole::User !== $messages[$cut]->role) {
            ++$cut;
        }

        // Aucun message de la personne après la coupe : on remonte jusqu'au précédent, quitte à
        // dépasser la limite, plutôt que d'ouvrir le fil sur une réponse ou sur rien.
        if ($cut >= \count($messages)) {
            $cut = min($first, \count($messages) - 1);

            while ($cut > 0 && MessageRole::User !== $messages[$cut]->role) {
                --$cut;
            }
        }

        return 0 === $cut ? [$messages, false] : [\array_slice($messages, $cut), true];
    }

    /**
     * @param list<ConversationMessage> $messages
     */
    private static function lastFromPerson(array $messages): ?int
    {
        for ($index = \count($messages) - 1; $index >= 0; --$index) {
            if (MessageRole::User === $messages[$index]->role) {
                return $index;
            }
        }

        return null;
    }
}
