<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un fichier de l'application, tel qu'elle le rouvre pour une réponse.
 */
final readonly class ReferencedFile
{
    /**
     * @param string $format le type du fichier, par exemple « application/pdf »
     * @param string $bytes  son contenu
     */
    public function __construct(
        public string $name,
        public string $format,
        public string $bytes,
    ) {
    }
}
