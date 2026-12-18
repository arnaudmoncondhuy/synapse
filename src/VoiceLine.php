<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La phrase qu'une réponse a écrite pour être dite, et la réponse sans elle.
 *
 * Pour une question dictée, le modèle ouvre sa réponse par `<voix>une phrase courte</voix>` :
 * seule cette phrase est lue, le reste s'affiche. Elle ne reste pas dans le fil, que le modèle
 * relit au tour suivant.
 *
 * Une balise restée sans fermeture laisse son contenu en place : on ne sait pas où la phrase
 * dite s'arrêtait, et tout retirer effacerait la réponse entière.
 */
final class VoiceLine
{
    /** La consigne d'une réponse à une question dictée. */
    public const string INSTRUCTION = <<<'TXT'
        UNE PARTIE DE TA RÉPONSE SERA LUE À VOIX HAUTE. Ouvre par <voix>le résumé de ta réponse écrite, en une ou deux phrases courtes, trente mots au plus</voix> : c'est la seule partie lue. Il répond d'abord à la question posée — un avis demandé se donne, une question fermée reçoit son oui ou son non —, puis dit ce que la personne retiendrait en lisant la suite : la date, l'heure ou le chiffre qui compte, ce qui a été fait. Jamais une annonce comme « voici le point », ni une description de la page à la place de la réponse, ni formule d'accueil, ni question de relance.
        Rien n'y figure qui ne se prononce : ni liste, ni lien, ni mise en forme, nombres et unités en toutes lettres.
        Après la balise, réponds comme d'habitude, mise en forme comprise : cette suite s'affiche à l'écran sans être lue, et doit se comprendre sans la phrase lue.
        TXT;

    /**
     * La phrase à dire, ou nulle quand la réponse n'en a pas écrit de complète.
     */
    public static function of(string $answer): ?string
    {
        return 1 === preg_match('#<voix>(.*?)</voix>#su', $answer, $found) && '' !== trim($found[1]) ? trim($found[1]) : null;
    }

    public static function removedFrom(string $answer): string
    {
        $answer = preg_replace('#<voix>.*?</voix>\s*#su', '', $answer, 1) ?? $answer;

        return preg_replace('#</?voix>#u', '', $answer) ?? $answer;
    }
}
