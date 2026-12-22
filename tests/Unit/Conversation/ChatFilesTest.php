<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation\ChatFiles;
use ArnaudMoncondhuy\Synapse\Conversation\FileRefused;
use ArnaudMoncondhuy\Synapse\Conversation\ReadFile;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\File;

final class ChatFilesTest extends TestCase
{
    private const string M4A = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom\0\0\0\x08free";

    public function testWithoutSettingsOnlyWhatThePackageKnowsIsAcceptedUpToTenMegabytes(): void
    {
        $files = new ChatFiles();

        self::assertInstanceOf(Document::class, $files->content($this->written("%PDF-1.4\n"), 'devis.pdf', false));
        self::assertSame(10 * 1024 * 1024, $files->maxBytes);
        self::assertSame(['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'], $files->accepted());
        self::assertSame(ChatFiles::NOT_ACCEPTED, self::refused($files, $this->written('une note'), 'note.txt', false));
        self::assertSame(ChatFiles::NOT_ACCEPTED_WITH_SOUNDS, self::refused($files, $this->written('une note'), 'note.txt', true));
        self::assertSame(ChatFiles::NOT_ACCEPTED, self::refused($files, '', 'parti.pdf', false), 'un fichier qui n\'est pas arrivé');
    }

    public function testTheApplicationAdmitsOtherTypesAsGenericFilesAndSetsTheirWeight(): void
    {
        $note = $this->written('une note');
        $files = new ChatFiles(maxBytes: 1024 * 1024 + 512 * 1024, types: ['text/*']);
        $content = $files->content($note, 'note.txt');

        self::assertInstanceOf(File::class, $content);
        self::assertSame([File::class, 'text/plain', 'note.txt', 'une note'], [$content::class, $content->getFormat(), $content->getFilename(), $content->asBinary()]);
        self::assertInstanceOf(Document::class, $files->content($this->written("%PDF-1.4\n"), 'devis.pdf'), 'un type connu reste ce qu\'il est');
        self::assertSame(ChatFiles::NOT_THIS_TYPE, self::refused($files, $this->written("PK\x03\x04".str_repeat("\0", 30)), 'archive.zip', true));
        self::assertStringContainsString('plus de 1,5 Mo', self::refused($files, $this->written(str_repeat('x', 1024 * 1024 + 512 * 1024 + 1)), 'lourd.txt', true));
        self::assertInstanceOf(File::class, new ChatFiles(types: [ChatFiles::ANY])->content($this->written("PK\x03\x04".str_repeat("\0", 30)), 'archive.zip', false), 'tout type');
    }

    public function testAVocalThatLooksLikeAVideoIsASoundWhenItsNameSaysSo(): void
    {
        $path = $this->written(self::M4A);
        self::assertSame('video/mp4', mime_content_type($path));

        $vocal = new ChatFiles()->content($path, 'Vocal.M4A');
        self::assertInstanceOf(Audio::class, $vocal);
        self::assertSame('audio/mp4', $vocal->getFormat());

        foreach (['m4a', 'aac', 'mp4a'] as $extension) {
            self::assertSame('audio/mp4', ChatFiles::typeOf('application/mp4', 'vocal.'.$extension));
        }

        self::assertSame('video/mp4', ChatFiles::typeOf('video/mp4', 'film.mp4'));
        self::assertSame('application/pdf', ChatFiles::typeOf('application/pdf', 'faux.m4a'), 'le nom ne change que ce qui ressemble à une vidéo MP4');
        self::assertSame(ChatFiles::NOT_ACCEPTED, self::refused(new ChatFiles(), $path, 'vocal.m4a', false), 'la fenêtre reste sans sons');
    }

    public function testOneFileBecomesAPartOfAMessageOutsideAnyRequestWithWhatWasReadInIt(): void
    {
        $content = new ChatFiles()->content($this->written(self::M4A), 'vocal.m4a', read: ' Rappelle-moi le pain ');

        self::assertInstanceOf(ReadFile::class, $content);
        self::assertSame('Rappelle-moi le pain', $content->text);
    }

    private function written(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'synapse');
        file_put_contents($path, $bytes);

        return $path;
    }

    private static function refused(ChatFiles $files, string $path, string $name, bool $sounds): string
    {
        try {
            $files->content($path, $name, $sounds);
        } catch (FileRefused $refused) {
            return $refused->getMessage();
        }

        self::fail('Le fichier devait être refusé.');
    }
}
