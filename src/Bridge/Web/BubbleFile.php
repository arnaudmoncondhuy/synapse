<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

/**
 * Une pièce jointe telle qu'un message la montre : son nom, et de quoi retrouver le fichier.
 */
final readonly class BubbleFile
{
    /**
     * @param int $place la place du fichier parmi les parties de son message
     */
    public function __construct(
        public string $name,
        public string $conversation,
        public string $message,
        public int $place,
        public bool $image,
    ) {
    }
}
