<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Chiffre ce que disent les conversations avant qu'elles se rangent en base, pour que la base
 * seule, copiée ou sauvegardée, ne les donne pas à lire. L'application le fournit, avec ses clés, et
 * le nomme sous `synapse.conversation_cipher` ; le paquet n'en a aucun d'office.
 *
 * Le compte est celui du fil, tel que l'application l'a donné en l'ouvrant : de quoi avoir une clé
 * par personne. Un même compte rouvre toujours ce qui a été chiffré pour lui.
 */
interface ConversationCipher
{
    /**
     * @param string      $text    des octets quelconques : un texte, ou le contenu d'un fichier joint
     * @param string|null $account le compte du fil ; nul pour un fil sans compte
     *
     * @return string un texte en UTF-8 — du base64, par exemple —, jamais des octets bruts
     */
    public function encrypt(#[\SensitiveParameter] string $text, ?string $account): string;

    /**
     * @param string $encrypted ce que {@see encrypt()} a rendu pour ce compte
     *
     * @return string|null le texte d'origine ; nul, ou une exception, quand il ne s'ouvre pas : la clé a changé, ou le texte n'est pas entier
     */
    public function decrypt(string $encrypted, ?string $account): ?string;
}
