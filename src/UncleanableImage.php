<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une image ne part pas : son format ne permet pas d'en retirer les informations cachées, ou le
 * fichier est abîmé. L'appel n'est pas parti, et ne s'est donc pas payé.
 */
final class UncleanableImage extends \RuntimeException
{
    public static function of(string $format): self
    {
        return new self(\sprintf('Une image au format « %s » ne peut pas être nettoyée de ses informations cachées (position, appareil, commentaires) : elle ne part pas. La convertir en JPEG, PNG ou WebP.', $format));
    }
}
