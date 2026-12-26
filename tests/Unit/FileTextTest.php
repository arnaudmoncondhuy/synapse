<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Poppler\PopplerFileText;
use ArnaudMoncondhuy\Synapse\Conversation\FileReading;
use ArnaudMoncondhuy\Synapse\Conversation\ReadFile;
use ArnaudMoncondhuy\Synapse\FileText;
use ArnaudMoncondhuy\Synapse\Testing\TinyPdf;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\Image;

/**
 * Le texte d'un fichier, tiré sur le serveur, sans IA.
 */
final class FileTextTest extends TestCase
{
    public function testAPdfThatCarriesTextIsReadOnTheServerWithoutAi(): void
    {
        if (null === self::pdftotext()) {
            self::markTestSkipped('pdftotext (poppler-utils) manque sur cette machine.');
        }

        $text = new PopplerFileText()->of(TinyPdf::of(['Convocation au conseil de classe', 'Mardi 12 janvier à 17 h, salle B204']), 'application/pdf');

        self::assertNotNull($text);
        self::assertStringContainsString('Convocation au conseil de classe', $text);
        self::assertStringContainsString('Mardi 12 janvier à 17 h', $text, 'les accents passent');
    }

    public function testAPdfIsReadWithoutTheApplicationsEnvironmentAndWithinItsBounds(): void
    {
        $command = new PopplerFileText(pages: 3)->command();

        self::assertStringContainsString('env -i PATH=/usr/bin:/bin', $command, 'aucune variable de l\'application, ses clés comprises, n\'atteint pdftotext');
        self::assertStringContainsString('setpriv --reuid=65534', $command, 'en root, la lecture se fait sous « nobody »');
        self::assertStringContainsString('ulimit -v', $command, 'la mémoire est bornée');
        self::assertStringContainsString('ulimit -t 5', $command, 'le temps de calcul aussi, même quand plus personne n\'attend la lecture');
        self::assertStringContainsString('-l 3 - -', $command, 'les pages sont bornées, le fichier arrive par l\'entrée');
        self::assertStringContainsString('head -c', $command, 'la sortie est bornée à la source');
    }

    public function testAScannedPdfOrAFormatThatIsNotReadGivesNoText(): void
    {
        $reader = new PopplerFileText();

        self::assertNull($reader->of('%PDF-1.4 rien de lisible', 'application/pdf'), 'un PDF sans texte ne rend rien');
        self::assertNull($reader->of('pas un PDF du tout', 'application/pdf'), 'ce qui ne commence pas comme un PDF ne se lit pas');
        self::assertNull($reader->of("\x89PNG\r\n", 'image/png'), 'une image ne se lit pas sans IA');
    }

    public function testATextFileIsReadAsItIsTidiedAndCut(): void
    {
        $reader = new PopplerFileText(length: 120);
        $latin = (string) mb_convert_encoding("Liste des fournitures\r\n\r\n\r\n\r\nCahier, règle,\tstylo   bleu\x07", 'Windows-1252', 'UTF-8');

        self::assertSame("Liste des fournitures\n\nCahier, règle, stylo bleu", $reader->of($latin, 'text/plain; charset=windows-1252'), 'en UTF-8, sans caractère de contrôle, sans espaces ni lignes vides en série');
        self::assertNull($reader->of('ok', 'text/plain'), 'trop peu de lettres : rien');

        $long = $reader->of(str_repeat('mot ', 100), 'text/plain');
        self::assertNotNull($long);
        self::assertStringEndsWith(' …', $long);
        self::assertSame(122, mb_strlen($long), 'coupé à la longueur réglée');
    }

    public function testAPdfJoinedToTheChatGoesToTheModelAsTextAndTheFileIsKept(): void
    {
        $text = new class implements FileText {
            public function of(string $bytes, string $format): ?string
            {
                return 'application/pdf' === $format && str_contains($bytes, 'texte') ? 'Le texte du PDF.' : null;
            }
        };
        $reading = new FileReading($text);
        $pdf = new Document('%PDF-1.4 texte', 'application/pdf', 'convocation.pdf');

        $read = $reading->read($pdf);
        self::assertInstanceOf(ReadFile::class, $read);
        self::assertSame('Le texte du PDF.', $read->text);
        self::assertSame($pdf, $read->file, 'le fichier se garde tel quel');

        $scanned = new Document('%PDF-1.4 scanné', 'application/pdf', 'scan.pdf');
        self::assertSame($scanned, $reading->read($scanned), 'un PDF scanné reste un document');

        $photo = new Image('octets', 'image/jpeg');
        self::assertSame($photo, $reading->read($photo), 'une image reste une image');
        $voice = new Audio('octets', 'audio/ogg');
        self::assertSame($voice, $reading->read($voice), 'un son reste un son');
    }

    private static function pdftotext(): ?string
    {
        foreach (['/usr/bin/pdftotext', '/bin/pdftotext', '/usr/local/bin/pdftotext'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}
