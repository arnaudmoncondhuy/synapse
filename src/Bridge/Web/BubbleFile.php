<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

/**
 * Une pièce jointe telle qu'un message la montre : son nom, et de quoi retrouver le fichier.
 */
final readonly class BubbleFile
{
    /**
     * @param int         $place  la place du fichier parmi les parties de son message
     * @param bool        $cited  vrai pour un fichier de l'application, cité sans être copié
     * @param string|null $url    où l'application montre le fichier cité ; nulle quand elle n'en a pas
     * @param bool        $made   vrai pour une image que l'IA a dessinée dans la conversation, ou un fichier qu'un calcul a produit
     * @param string      $format le type du fichier, par exemple « audio/mp4 »
     * @param string|null $read   ce que l'application en a déjà lu : la transcription d'un vocal, le texte d'un document
     */
    public function __construct(
        public string $name,
        public string $conversation,
        public string $message,
        public int $place,
        public bool $image,
        public bool $cited = false,
        public ?string $url = null,
        public bool $made = false,
        public string $format = '',
        public ?string $read = null,
    ) {
    }
}
