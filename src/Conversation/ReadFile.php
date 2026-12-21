<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\File;

/**
 * Un fichier joint à un message de la personne, que l'application a déjà lu : la transcription
 * d'un vocal, le texte d'un PDF, ce que montre une photo.
 *
 * Le fichier se garde comme toute pièce jointe et se relit de même ; le modèle, lui, reçoit le
 * texte à sa place, sans que le fichier soit relu. La transcription d'un audio est la parole de la
 * personne ; le texte lu d'un autre fichier, qu'un autre a pu écrire, part dans le cadre d'une
 * donnée venue du dehors.
 */
final readonly class ReadFile implements ContentInterface
{
    public function __construct(
        public File $file,
        public string $text,
    ) {
    }
}
