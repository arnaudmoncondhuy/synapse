<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\BriefPiece;
use ArnaudMoncondhuy\Synapse\BriefReading;
use ArnaudMoncondhuy\Synapse\Gateway\BriefReader;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Ce qu'un appel donne à lire au modèle, morceau par morceau : les morceaux que l'application
 * nomme, retrouvés dans ce qui part, et la part qu'aucun ne décrit.
 */
final class BriefTest extends TestCase
{
    public function testEachNamedPieceIsFoundWhereItStandsAndTheRestCountsAsUndescribed(): void
    {
        $brief = new Brief();
        $role = $brief->part('Consigne du tri', 'Tu ranges les notes par thème.');
        $notes = $brief->part('Les notes', "1. Acheter des piles\n2. Rendre la perceuse", 2);

        $read = $brief->readIn([$role, "Voici les notes :\n".$notes."\n\n"]);

        self::assertSame(['Consigne du tri', 'Les notes'], array_map(static fn (BriefPiece $piece): string => $piece->name, $read->pieces));
        self::assertSame(mb_strlen($role), $read->pieces[0]->signs);
        self::assertNull($read->pieces[0]->count);
        self::assertSame(2, $read->pieces[1]->count);
        self::assertSame(mb_strlen($role) + mb_strlen($notes), $read->described);
        self::assertSame(mb_strlen('Voici les notes :'), $read->undescribed, 'les blancs qui séparent deux morceaux ne comptent pas');
    }

    public function testAPieceThatComesBackTwiceCountsTwiceAndAPieceInsideAnotherIsCoveredOnce(): void
    {
        $brief = new Brief();
        $place = $brief->part('Un lieu', 'Maison, rue des Lilas');
        $places = $brief->part('Les lieux', "Lieux : $place ; Travail", 2);

        $read = $brief->readIn([$places, $place]);

        self::assertSame(['Les lieux', 'Un lieu'], array_map(static fn (BriefPiece $piece): string => $piece->name, $read->pieces));
        self::assertSame(2 * mb_strlen($place), $read->pieces[1]->signs);
        self::assertSame(mb_strlen($places) + mb_strlen($place), $read->described);
        self::assertSame(0, $read->undescribed);
    }

    public function testATooShortOrEmptyTextIsNotKeptAndTheOldestPiecesAreForgottenPastTheLimit(): void
    {
        $brief = new Brief();
        $brief->part('Court', 'Oui');
        $brief->part('', 'Un texte sans nom, assez long');

        self::assertSame([], $brief->readIn(['Oui. Un texte sans nom, assez long'])->pieces);

        for ($index = 0; $index <= Brief::KEPT; ++$index) {
            $brief->part('Morceau '.$index, \sprintf('Le morceau numéro %04d', $index));
        }

        $read = $brief->readIn(['Le morceau numéro 0000 puis Le morceau numéro 0001']);

        self::assertSame(['Morceau 1'], array_map(static fn (BriefPiece $piece): string => $piece->name, $read->pieces));
    }

    public function testNothingStaysFromOnePassToTheNext(): void
    {
        $brief = new Brief();
        $brief->part('Les notes', 'Acheter des piles pour la télécommande');
        $brief->reset();

        $read = $brief->readIn(['Acheter des piles pour la télécommande']);

        self::assertSame([], $read->pieces);
        self::assertSame(mb_strlen('Acheter des piles pour la télécommande'), $read->undescribed);
    }

    public function testWhatAToolGaveBackAnEarlierAnswerAndAJoinedFileAreNamedWithoutTheApplication(): void
    {
        $brief = new Brief();
        $role = $brief->part('Consigne', 'Réponds en peu de mots.');
        $call = new ToolCall('call-1', 'search_notes', ['query' => 'piles']);

        $read = new BriefReader($brief)->read(new MessageBag(
            Message::forSystem($role),
            Message::ofUser(new Text('Que reste-t-il à faire ?'), Image::fromDataUrl('data:image/png;base64,iVBORw0KGgo=')),
            Message::ofAssistant($call),
            Message::ofToolCall($call, 'Deux notes trouvées.'),
        ));

        self::assertNotNull($read);
        self::assertSame(['Consigne', BriefReader::FILES, BriefReader::ANSWERS, BriefReader::TOOL.'search_notes'], array_map(static fn (BriefPiece $piece): string => $piece->name, $read->pieces));
        self::assertSame(1, $read->pieces[1]->count);
        self::assertSame(mb_strlen('Deux notes trouvées.'), $read->pieces[3]->signs);
        self::assertSame(mb_strlen('Que reste-t-il à faire ?'), $read->undescribed);
    }

    public function testTheLogKeepsNamesAndSizesOnlyAndReadsThemBack(): void
    {
        $read = new BriefReading([new BriefPiece('Les notes', 120, 3)], 120, 15);

        $stored = $read->toArray();

        self::assertSame(['pieces' => [['name' => 'Les notes', 'signs' => 120, 'count' => 3]], 'described' => 120, 'undescribed' => 15], $stored);
        self::assertEquals($read, BriefReading::fromArray(json_decode((string) json_encode($stored), true)));
        self::assertNull(BriefReading::fromArray('pas un relevé'));
    }
}
