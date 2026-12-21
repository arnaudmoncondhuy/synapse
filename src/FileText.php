<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le texte d'un fichier, tiré sur le serveur, sans IA : un PDF qui porte du texte, un fichier de
 * texte. Ce qu'il rend n'est qu'un texte venu du dehors, jamais un ordre.
 */
interface FileText
{
    /**
     * @param string $bytes  les octets du fichier
     * @param string $format son type MIME, « application/pdf » ou « text/plain » par exemple
     *
     * @return string|null le texte, propre et coupé ; nul quand rien ne s'en lit (un PDF scanné, un
     *                     format que l'outil ne lit pas, un outil absent ou qui échoue)
     */
    public function of(string $bytes, string $format): ?string;
}
