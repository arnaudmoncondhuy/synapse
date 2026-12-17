<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Retire d'une image les informations cachées qui peuvent dire où et par qui elle a été prise
 * (EXIF, dont la position GPS, XMP, IPTC, commentaires), sans toucher aux pixels. Une photo JPEG
 * garde seulement son sens de lecture, pour ne pas arriver couchée, et perd ce qui suit la fin de
 * l'image principale (les images annexes qu'y glissent les téléphones, avec leurs propres
 * informations).
 */
final class ImageMetadata
{
    /**
     * L'image sans ses informations cachées, ou null pour un format qu'on ne sait pas nettoyer : une
     * image qui ne se nettoie pas ne doit pas partir.
     */
    public static function strip(string $bytes, string $mimeType): ?string
    {
        try {
            return match ($mimeType) {
                'image/jpeg' => self::jpeg($bytes),
                'image/png' => self::png($bytes),
                'image/webp' => self::webp($bytes),
                default => null,
            };
        } catch (\ValueError|\TypeError) {
            // Un fichier abîmé ou piégé ne se nettoie pas : il ne part pas.
            return null;
        }
    }

    /**
     * Vrai quand un fichier qui n'est pas une image porte peut-être une position qu'on ne sait pas
     * retirer : un PDF qui embarque une photo avec son EXIF, un son d'une autre appli avec le lieu
     * de l'enregistrement (atomes MP4 « ©xyz » ou « loci »).
     */
    public static function mayCarryLocation(string $bytes, string $mimeType): bool
    {
        return match (true) {
            'application/pdf' === $mimeType => str_contains($bytes, "Exif\0\0"),
            str_starts_with($mimeType, 'audio/'), str_starts_with($mimeType, 'video/') => str_contains($bytes, "\xA9xyz") || str_contains($bytes, 'loci'),
            default => false,
        };
    }

    /** Les segments gardés : JFIF, profil de couleurs, Adobe ; le reste des APPn et les commentaires partent. */
    private const array JPEG_KEPT = [0xE0, 0xE2, 0xEE];

    private static function jpeg(string $bytes): ?string
    {
        if (!str_starts_with($bytes, "\xFF\xD8")) {
            return null;
        }
        $length = \strlen($bytes);
        $segments = [];
        $orientation = null;
        $pos = 2;
        while ($pos + 1 < $length) {
            if ("\xFF" !== $bytes[$pos]) {
                return null;
            }
            $marker = \ord($bytes[$pos + 1]);
            if (0xFF === $marker) {
                ++$pos;
                continue;
            }
            // Fin de l'image principale : ce qui suit n'en fait pas partie.
            if (0xD9 === $marker) {
                $segments[] = "\xFF\xD9";
                break;
            }
            if (0xDA === $marker) {
                // Un balayage : son en-tête, puis les données compressées jusqu'au prochain marqueur
                // (un 0xFF suivi d'autre chose que 0x00, un 0xFF de remplissage ou une reprise RSTn).
                if ($pos + 4 > $length) {
                    return null;
                }
                $header = 2 + self::uint('n', $bytes, $pos + 2);
                $start = $pos;
                $pos += $header;
                if ($pos >= $length) {
                    return null;
                }
                while (false !== ($pos = strpos($bytes, "\xFF", $pos)) && $pos + 1 < $length) {
                    $next = \ord($bytes[$pos + 1]);
                    if (0x00 !== $next && 0xFF !== $next && ($next < 0xD0 || $next > 0xD7)) {
                        break;
                    }
                    $pos += 0xFF === $next ? 1 : 2;
                }
                if (false === $pos || $pos + 1 >= $length) {
                    return null;
                }
                $segments[] = substr($bytes, $start, $pos - $start);
                continue;
            }
            if (0x01 === $marker || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $segments[] = substr($bytes, $pos, 2);
                $pos += 2;
                continue;
            }
            if ($pos + 4 > $length) {
                return null;
            }
            $size = self::uint('n', $bytes, $pos + 2);
            $segment = substr($bytes, $pos, 2 + $size);
            $pos += 2 + $size;
            if (0xE1 === $marker && str_starts_with(substr($segment, 4), "Exif\0\0")) {
                $orientation = self::orientation(substr($segment, 10));
            }
            // L'APP2 « MPF » désigne les images annexes, qui ne suivent plus.
            $isMetadata = 0xFE === $marker
                || ($marker >= 0xE0 && $marker <= 0xEF && !\in_array($marker, self::JPEG_KEPT, true))
                || (0xE2 === $marker && str_starts_with(substr($segment, 4), "MPF\0"));
            if (!$isMetadata) {
                $segments[] = $segment;
            }
        }

        if (null !== $orientation && 1 !== $orientation) {
            $at = isset($segments[0]) && str_starts_with($segments[0], "\xFF\xE0") ? 1 : 0;
            array_splice($segments, $at, 0, [self::orientationSegment($orientation)]);
        }

        return "\xFF\xD8".implode('', $segments);
    }

    /**
     * Le sens de lecture noté dans un bloc EXIF (balise 0x0112 du premier répertoire), s'il y est.
     */
    private static function orientation(string $tiff): ?int
    {
        $order = substr($tiff, 0, 2);
        if ('II' !== $order && 'MM' !== $order) {
            return null;
        }
        $u16 = static fn (int $at): ?int => $at + 2 <= \strlen($tiff) ? self::uint('II' === $order ? 'v' : 'n', $tiff, $at) : null;
        $u32 = static fn (int $at): ?int => $at + 4 <= \strlen($tiff) ? self::uint('II' === $order ? 'V' : 'N', $tiff, $at) : null;
        $directory = $u32(4);
        $count = null === $directory ? null : $u16($directory);
        for ($i = 0; null !== $count && $i < $count; ++$i) {
            $entry = $directory + 2 + 12 * $i;
            if (0x0112 === $u16($entry)) {
                $value = $u16($entry + 8);

                return null !== $value && $value >= 1 && $value <= 8 ? $value : null;
            }
        }

        return null;
    }

    /**
     * Un bloc EXIF qui ne porte que le sens de lecture.
     */
    private static function orientationSegment(int $orientation): string
    {
        $tiff = "MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('n', $orientation)."\x00\x00".pack('N', 0);
        $payload = "Exif\0\0".$tiff;

        return "\xFF\xE1".pack('n', 2 + \strlen($payload)).$payload;
    }

    /**
     * Les morceaux d'un PNG qui gardent l'image telle qu'on la voit : pixels, palette, transparence,
     * couleurs, animation. Tout autre morceau (EXIF, textes, certificats d'origine…) part.
     */
    private const array PNG_KEPT = ['IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'mDCV', 'cLLI', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT'];

    private static function png(string $bytes): ?string
    {
        $signature = "\x89PNG\r\n\x1A\n";
        if (!str_starts_with($bytes, $signature)) {
            return null;
        }
        $out = $signature;
        $pos = 8;
        $length = \strlen($bytes);
        while ($pos + 8 <= $length) {
            $size = self::uint('N', $bytes, $pos);
            $type = substr($bytes, $pos + 4, 4);
            $chunk = substr($bytes, $pos, 12 + $size);
            if (\strlen($chunk) !== 12 + $size) {
                return null;
            }
            $pos += 12 + $size;
            if (\in_array($type, self::PNG_KEPT, true)) {
                $out .= $chunk;
            }
            if ('IEND' === $type) {
                break;
            }
        }

        return $out;
    }

    /** Les morceaux d'un WebP qui gardent l'image : pixels, transparence, animation, couleurs. */
    private const array WEBP_KEPT = ['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP'];

    private static function webp(string $bytes): ?string
    {
        if (!str_starts_with($bytes, 'RIFF') || 'WEBP' !== substr($bytes, 8, 4)) {
            return null;
        }
        $body = '';
        $pos = 12;
        $length = \strlen($bytes);
        while ($pos + 8 <= $length) {
            $type = substr($bytes, $pos, 4);
            $size = self::uint('V', $bytes, $pos + 4);
            $chunk = substr($bytes, $pos, 8 + $size + ($size % 2));
            $pos += 8 + $size + ($size % 2);
            if (!\in_array($type, self::WEBP_KEPT, true)) {
                continue;
            }
            if ('VP8X' === $type && \strlen($chunk) > 8) {
                // Les drapeaux qui annoncent un EXIF (0x08) et un XMP (0x04) retombent.
                $chunk[8] = \chr(\ord($chunk[8]) & ~0x0C);
            }
            $body .= $chunk;
        }

        return 'RIFF'.pack('V', 4 + \strlen($body)).'WEBP'.$body;
    }

    /**
     * Un entier non signé lu dans les octets, à la position donnée : sur deux octets (« n » gros-boutiste,
     * « v » petit-boutiste) ou quatre (« N », « V »). Rend 0 quand les octets manquent.
     */
    private static function uint(string $format, string $bytes, int $at): int
    {
        $width = 'n' === $format || 'v' === $format ? 2 : 4;
        if ($at < 0 || $at + $width > \strlen($bytes)) {
            return 0;
        }
        $value = unpack($format, $bytes, $at);

        return false === $value ? 0 : (int) $value[1];
    }
}
