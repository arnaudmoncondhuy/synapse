<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui reste d'une phrase quand on lui retire ce qui ne se prononce pas.
 *
 * La consigne demande au modèle de n'écrire que ce qui se dit, mais il lui arrive de poser une
 * puce ou une emphase : la voix épellerait alors « étoile étoile important étoile étoile ». Le
 * filtre retire les signes de mise en forme courants sans interpréter le Markdown : aucun signe
 * ne se prononce, et la phrase n'est pas reformée.
 */
final class Speakable
{
    public static function of(string $sentence): string
    {
        // Le code entre accents graves part entier : un nom de fichier lu à voix haute s'épelle.
        $spoken = preg_replace('/`{1,3}[^`]*`{1,3}/u', '', $sentence) ?? $sentence;

        // Un lien se lit par son texte, jamais par son adresse.
        $spoken = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $spoken) ?? $spoken;
        $spoken = preg_replace('#https?://\S+#u', '', $spoken) ?? $spoken;

        // Les signes d'emphase, de titre et de citation.
        $spoken = preg_replace('/[*_#>]+/u', '', $spoken) ?? $spoken;

        // La puce d'une liste, en tête de ligne seulement : un tiret au milieu d'une phrase est
        // un trait d'union ou une incise.
        $spoken = preg_replace('/^\s*(?:[-–—•]|\d+[.)])\s+/mu', '', $spoken) ?? $spoken;

        // Les lignes vides, les blancs doublés par un retrait et ceux laissés en tête de ligne.
        $spoken = preg_replace('/\n{2,}/u', "\n", $spoken) ?? $spoken;
        $spoken = preg_replace('/[ \t]{2,}/u', ' ', $spoken) ?? $spoken;

        return trim(preg_replace('/^[ \t]+/mu', '', $spoken) ?? $spoken);
    }
}
