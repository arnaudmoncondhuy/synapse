<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un fichier de l'application, tel qu'elle le laisse citer dans un message sans le copier : le
 * fil garde sa référence, et l'application le rouvre à chaque réponse, avec les droits de la
 * personne du fil.
 */
final readonly class FileReference
{
    public const int REFERENCE_LENGTH = 190;

    /**
     * @param string $reference ce par quoi l'application retrouve le fichier, par exemple « document:42 »
     * @param string $format    le type du fichier, par exemple « application/pdf »
     */
    public function __construct(
        public string $reference,
        public string $name,
        public string $format,
    ) {
        if ('' === $reference || \strlen($reference) > self::REFERENCE_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Une référence de fichier compte de 1 à %d octets.', self::REFERENCE_LENGTH));
        }
    }
}
