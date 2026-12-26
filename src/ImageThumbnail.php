<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une petite copie d'une image, pour la montrer en vignette : son plus petit côté ramené à
 * {@see self::SIDE} pixels, en WebP. L'original ne change pas ; c'est lui qui part au modèle et
 * qui s'ouvre en grand.
 *
 * Sans l'extension GD, pour une image qu'elle ne lit pas ou pour une image démesurée, il n'y a pas de copie : la vignette
 * montre alors l'original.
 */
final class ImageThumbnail
{
    /** Le plus petit côté de la copie : une vignette de 110 pixels, nette sur un écran trois fois plus dense. */
    public const int SIDE = 320;

    /** Le plus de points d'une image décodée : au-delà, une image de quelques octets prendrait toute la mémoire. */
    private const int MAX_PIXELS = 40_000_000;

    /**
     * Si l'image annonce une taille, et qu'elle ne dépasse pas ce nombre de points.
     */
    public static function decodable(string $bytes, int $maxPixels = self::MAX_PIXELS): bool
    {
        $size = @getimagesizefromstring($bytes);

        return false !== $size && $size[0] > 0 && $size[1] > 0 && $size[0] * $size[1] <= $maxPixels;
    }

    /**
     * @return array{bytes: string, format: string}|null la copie, ou nul quand l'original est déjà assez petit ou ne se lit pas
     */
    public static function of(string $bytes): ?array
    {
        if (!\function_exists('imagecreatefromstring') || !\function_exists('imagewebp') || !self::decodable($bytes)) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);

        if (false === $source) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $ratio = self::SIDE / min($width, $height);

        if ($ratio >= 1) {
            return null;
        }

        $copy = imagescale($source, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));

        if (false === $copy) {
            return null;
        }

        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        ob_start();
        $written = imagewebp($copy, null, 80);
        $out = (string) ob_get_clean();

        return $written && '' !== $out ? ['bytes' => $out, 'format' => 'image/webp'] : null;
    }
}
