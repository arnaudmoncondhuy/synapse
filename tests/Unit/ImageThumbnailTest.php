<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\ImageThumbnail;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class ImageThumbnailTest extends TestCase
{
    #[RequiresPhpExtension('gd')]
    public function testAPhotoIsShownInTheThreadAsASmallCopyAndKeepsItsOriginal(): void
    {
        $photo = imagecreatetruecolor(2000, 1500);
        \assert(false !== $photo);
        imagefill($photo, 0, 0, (int) imagecolorallocate($photo, 200, 40, 40));
        ob_start();
        imagejpeg($photo, null, 95);
        $original = (string) ob_get_clean();

        $copy = ImageThumbnail::of($original);

        self::assertNotNull($copy);
        self::assertSame('image/webp', $copy['format']);
        $size = getimagesizefromstring($copy['bytes']);
        self::assertSame([427, 320], [$size[0] ?? 0, $size[1] ?? 0], 'le plus petit côté passe à 320 pixels, les proportions restent');
        self::assertLessThan(\strlen($original), \strlen($copy['bytes']));
    }

    public function testAnImageThatAnnouncesAnEnormousSizeIsNeverDecoded(): void
    {
        $png = static fn (int $width, int $height): string => "\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.pack('NN', $width, $height)."\x08\x02\0\0\0".str_repeat("\0", 16);

        self::assertTrue(ImageThumbnail::decodable($png(8000, 5000)), 'une grande photo de téléphone passe');
        self::assertFalse(ImageThumbnail::decodable($png(30000, 30000)));
        self::assertFalse(ImageThumbnail::decodable('pas une image'));
    }

    public function testAnImageAlreadySmallOrUnreadableHasNoCopy(): void
    {
        self::assertNull(ImageThumbnail::of('pas une image'));
    }
}
