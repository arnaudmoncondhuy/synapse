<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\ImageMetadata;
use PHPUnit\Framework\TestCase;

final class ImageMetadataTest extends TestCase
{
    public function testAJpegLosesItsHiddenInformationButKeepsItsOrientation(): void
    {
        $tiff = "MM\x00\x2A".pack('N', 8).pack('n', 2)
            .pack('nnN', 0x0112, 3, 1).pack('n', 6)."\x00\x00"
            .pack('nnN', 0x8825, 4, 1).pack('N', 0)
            .pack('N', 0).'GPS 49.6 1.4';
        $exif = "Exif\0\0".$tiff;
        $comment = 'Pris chez moi';
        $scan = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00\xAB\xCD\xFF\x00\xEF";
        $jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\0\x01\x01\x00\x00\x01\x00\x01\x00\x00"
            ."\xFF\xE1".pack('n', 2 + \strlen($exif)).$exif
            ."\xFF\xFE".pack('n', 2 + \strlen($comment)).$comment
            .$scan."\xFF\xD9"
            .'image annexe, avec ses propres informations';

        $stripped = ImageMetadata::strip($jpeg, 'image/jpeg');

        self::assertIsString($stripped);
        self::assertStringNotContainsString('GPS', $stripped);
        self::assertStringNotContainsString($comment, $stripped);
        self::assertStringNotContainsString('image annexe', $stripped);
        self::assertStringContainsString($scan, $stripped, 'les pixels ne changent pas');
        self::assertStringContainsString(pack('nnN', 0x0112, 3, 1).pack('n', 6), $stripped, 'la photo ne doit pas arriver couchée');
    }

    public function testAPngLosesEveryChunkThatIsNotThePicture(): void
    {
        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $ihdr = $chunk('IHDR', pack('NN', 1, 1)."\x08\x02\x00\x00\x00");
        $idat = $chunk('IDAT', "\x78\x9C\x63\x60\x60\x60\x00\x00\x00\x04\x00\x01");
        $png = "\x89PNG\r\n\x1A\n".$ihdr.$chunk('tEXt', "Author\0Une personne").$chunk('eXIf', 'GPS').$idat.$chunk('IEND', '');

        $stripped = ImageMetadata::strip($png, 'image/png');

        self::assertSame("\x89PNG\r\n\x1A\n".$ihdr.$idat.$chunk('IEND', ''), $stripped);
    }

    public function testAWebpLosesItsExifAndNoLongerAnnouncesIt(): void
    {
        $vp8x = 'VP8X'.pack('V', 10)."\x0C".str_repeat("\x00", 9);
        $vp8 = 'VP8 '.pack('V', 2)."\xAB\xCD";
        $exif = 'EXIF'.pack('V', 3).'GPS'."\x00";
        $body = 'WEBP'.$vp8x.$vp8.$exif;

        $stripped = ImageMetadata::strip('RIFF'.pack('V', \strlen($body)).$body, 'image/webp');

        self::assertIsString($stripped);
        self::assertStringNotContainsString('GPS', $stripped);
        self::assertStringContainsString($vp8, $stripped);
        self::assertSame("\x00", $stripped[20], 'les drapeaux EXIF et XMP retombent');
    }

    public function testAFormatThatCannotBeCleanedIsNotReturned(): void
    {
        self::assertNull(ImageMetadata::strip('GIF89a', 'image/gif'));
        self::assertNull(ImageMetadata::strip('pas une image', 'image/jpeg'));
    }

    public function testATruncatedImageNeverRaisesAnError(): void
    {
        $samples = [
            'image/jpeg' => "\xFF\xD8\xFF\xE1\x00\x10Exif\0\0II*\0\x08\0\0\0\xFF\xDA\x00\x04\x00\x00\xAB\xFF\xD9",
            'image/png' => "\x89PNG\r\n\x1A\n\x00\x00\x00\x00IHDR\x00\x00\x00\x00\x00\x00\x00\x00IEND\xAE\x42\x60\x82",
            'image/webp' => "RIFF\x1A\x00\x00\x00WEBPVP8 \x02\x00\x00\x00\xAB\xCDEXIF\x02\x00\x00\x00\x01\x02",
        ];

        $tried = 0;

        foreach ($samples as $type => $bytes) {
            for ($length = 0; $length <= \strlen($bytes); ++$length) {
                // Coupé à n'importe quel endroit, le fichier se nettoie ou se refuse, sans erreur.
                ImageMetadata::strip(substr($bytes, 0, $length), $type);
                ++$tried;
            }
        }

        self::assertSame(array_sum(array_map(static fn (string $bytes): int => \strlen($bytes) + 1, $samples)), $tried);
    }

    public function testAFileThatMayCarryALocationIsRecognised(): void
    {
        self::assertTrue(ImageMetadata::mayCarryLocation("%PDF-1.7 ... Exif\0\0 ...", 'application/pdf'));
        self::assertFalse(ImageMetadata::mayCarryLocation('%PDF-1.7 texte seul', 'application/pdf'));
        self::assertTrue(ImageMetadata::mayCarryLocation("....\xA9xyz+49.6+001.4/", 'audio/mp4'));
    }
}
