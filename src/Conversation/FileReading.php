<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\FileText;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Video;

/**
 * Lit sur le serveur, sans IA, le texte d'un fichier joint : un PDF qui porte du texte part alors
 * au modèle en texte ({@see ReadFile}), qui coûte moins qu'un document et que tout modèle lit. Le
 * fichier se garde tel quel. Une image, un son, une vidéo, un PDF scanné restent des fichiers.
 */
final readonly class FileReading
{
    public function __construct(
        private FileText $text,
    ) {
    }

    public function read(ContentInterface $content): ContentInterface
    {
        if (!$content instanceof File || $content instanceof Image || $content instanceof Audio || $content instanceof Video) {
            return $content;
        }

        $text = $this->text->of($content->asBinary(), $content->getFormat());

        return null === $text ? $content : new ReadFile($content, $text);
    }
}
