<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\FileReference;
use Symfony\AI\Platform\Message\Content\ContentInterface;

/**
 * Un fichier de l'application cité dans un message de la personne : seule sa référence se garde.
 */
final readonly class CitedFile implements ContentInterface
{
    public function __construct(
        public FileReference $file,
    ) {
    }
}
