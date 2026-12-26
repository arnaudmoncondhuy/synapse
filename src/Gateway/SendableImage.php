<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\ImageMetadata;
use ArnaudMoncondhuy\Synapse\ImageThumbnail;
use Symfony\AI\Platform\Message\Content\Image;

/**
 * Une image telle qu'elle part à un modèle : sans ses informations cachées, et dans un format que
 * tous les modèles qui lisent les images prennent.
 *
 * Un JPEG, un PNG ou un WebP se nettoie sans toucher à ses pixels. Une image d'un autre format que
 * le serveur sait ouvrir (un GIF, par l'extension GD) est refaite en PNG ; d'une image animée, il
 * reste la première vue. Une image que le serveur ne sait pas ouvrir (HEIC, fichier abîmé)
 * ou trop grande pour être refaite part telle quelle.
 *
 * @internal
 */
final class SendableImage
{
    /** Le plus de points d'une image refaite : la conversion se rejoue à chaque appel, et ne doit prendre ni la mémoire ni le temps d'une réponse. */
    private const int MAX_PIXELS = 4_000_000;

    public static function of(Image $image): Image
    {
        $bytes = $image->asBinary();
        $clean = ImageMetadata::strip($bytes, $image->getFormat());

        if (null !== $clean) {
            return new Image($clean, $image->getFormat(), $image->asPath());
        }

        $png = self::png($bytes);

        return null === $png ? $image : new Image($png, 'image/png', $image->asPath());
    }

    private static function png(string $bytes): ?string
    {
        if (!\function_exists('imagecreatefromstring') || !\function_exists('imagepng') || !ImageThumbnail::decodable($bytes, self::MAX_PIXELS)) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);

        if (false === $source) {
            return null;
        }

        imagepalettetotruecolor($source);
        imagesavealpha($source, true);
        ob_start();
        $written = imagepng($source);
        $png = (string) ob_get_clean();

        return $written && '' !== $png ? $png : null;
    }
}
