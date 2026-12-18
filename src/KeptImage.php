<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que l'outil de dessin dit au modèle d'une image rangée, et ce que la fenêtre en relit pour la
 * montrer : les deux lisent le même texte, écrit à un seul endroit.
 */
final class KeptImage
{
    /** le nom de l'outil qui dessine, tel que le fil le garde */
    public const string TOOL = 'generate_image';

    /** ce que la fenêtre écrit sous une image dessinée, et son texte de remplacement */
    public const string MENTION = 'Image créée par une IA';

    private const string OPENING = 'Image créée (';

    /**
     * Le compte rendu que reçoit le modèle quand l'image est rangée à cette adresse.
     */
    public static function told(string $address): string
    {
        return \sprintf('%s%s) : elle s\'affiche dans la conversation, avec la mention qu\'elle est faite par une IA. N\'écris ni lien ni syntaxe d\'image, et ne la décris pas en détail : dis en une phrase ce que tu as dessiné.', self::OPENING, $address);
    }

    /**
     * L'adresse que nomme ce compte rendu, ou nulle quand il n'en nomme pas qu'une page puisse
     * montrer : seules passent une adresse du site même, qui commence par une seule barre, et une
     * adresse en https, sans espace ni guillemet.
     */
    public static function addressIn(string $told): ?string
    {
        if (!str_starts_with($told, self::OPENING)) {
            return null;
        }

        $end = strpos($told, ') : ', \strlen(self::OPENING));
        $address = false === $end ? '' : substr($told, \strlen(self::OPENING), $end - \strlen(self::OPENING));

        if ('' === $address || 1 === preg_match('/[\s"\'<>`\\\\]/', $address)) {
            return null;
        }

        $local = str_starts_with($address, '/') && !str_starts_with($address, '//');

        return $local || str_starts_with($address, 'https://') ? $address : null;
    }
}
