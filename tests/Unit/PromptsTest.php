<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\BriefPiece;
use ArnaudMoncondhuy\Synapse\Editing\PromptEditor;
use ArnaudMoncondhuy\Synapse\Editing\TextDiff;
use ArnaudMoncondhuy\Synapse\Prompt;
use ArnaudMoncondhuy\Synapse\PromptRejected;
use ArnaudMoncondhuy\Synapse\Prompts;
use ArnaudMoncondhuy\Synapse\PromptVariable;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryPromptStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPrompts;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PromptsTest extends TestCase
{
    private const array VALUES = ['prenom' => 'Zoé', 'faits' => 'Elle a un chat.'];

    private InMemoryPromptStore $store;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->store = new InMemoryPromptStore();
        $this->clock = new MockClock('2026-12-28 09:00');
    }

    public function testTheTextOfTheCodeServesUntilAPersonChangesItAndServesAgainOnceRestored(): void
    {
        $prompts = $this->prompts();
        $prompt = $this->discussion($prompts);
        self::assertSame("Tu aides Zoé à ranger ses notes.\nPour en garder une, appelle garder_note.", $prompts->text('discussion', self::VALUES));

        $this->editor($prompts)->save($prompt, 'Aide {{prenom}} avec garder_note.', 'compte-7');
        self::assertSame('Aide Zoé avec garder_note.', $prompts->text('discussion', self::VALUES));

        $this->editor($prompts)->restore($prompt, 'compte-7');
        self::assertStringStartsWith('Tu aides Zoé', $prompts->text('discussion', self::VALUES));
        self::assertCount(2, $this->store->history('discussion'), 'revenir au code garde l\'historique');
    }

    public function testTheBlanksAroundAPieceStayThoseOfTheCodeSoAChangedPieceNeverSticksToItsNeighbours(): void
    {
        $prompts = $this->prompts("\n\nTu aides {{ prenom }} : garder_note. ");
        $this->editor($prompts)->save($this->discussion($prompts), '  Aide {{ prenom }} : garder_note.', 'compte-7');

        self::assertSame("\n\nAide Zoé : garder_note. ", $prompts->text('discussion', self::VALUES));
    }

    public function testAValueIsNeverReadAgainAsAVariable(): void
    {
        self::assertStringStartsWith('Tu aides {{ faits }} à ranger', $this->prompts()->text('discussion', ['prenom' => '{{ faits }}', 'faits' => 'un secret']));
    }

    public function testTheCodeGivesEveryDeclaredVariableEvenThoseItsTextDoesNotUseSoAPersonMayAddThem(): void
    {
        $prompts = $this->prompts();
        $this->editor($prompts)->save($this->discussion($prompts), 'Aide {{ prenom }}, garder_note. {{ faits }}', 'compte-7');
        self::assertSame('Aide Zoé, garder_note. Elle a un chat.', $prompts->text('discussion', self::VALUES));

        try {
            $prompts->text('discussion', ['prenom' => 'Zoé']);
            self::fail('La valeur manquante est passée.');
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString('attend une valeur pour : faits', $refused->getMessage());
        }
    }

    public function testAValueTheConsigneDoesNotDeclareIsRefused(): void
    {
        try {
            $this->prompts()->text('discussion', self::VALUES + ['ville' => 'Dieppe']);
            self::fail('La valeur inconnue est passée.');
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString('ne déclare pas : ville', $refused->getMessage());
        }
    }

    #[DataProvider('unusableTexts')]
    public function testATextThatCouldNotServeIsRefused(string $text, string $why): void
    {
        $prompts = $this->prompts();

        try {
            $this->editor($prompts)->save($this->discussion($prompts), $text, 'compte-7');
            self::fail('le texte aurait dû être refusé');
        } catch (PromptRejected $rejected) {
            self::assertStringContainsString($why, implode(' ', $rejected->faults));
        }

        self::assertSame([], $this->store->history('discussion'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableTexts(): iterable
    {
        yield 'vide' => [" \r\n ", 'vide'];
        yield 'une variable inconnue' => ['Aide {{ prénom }}.', '« {{ prénom }} » n\'existe pas'];
        yield 'des octets qui ne sont pas du texte' => ["Aide {{ prenom }} \xE9 : garder_note.", 'ne se lisent pas'];
        yield 'trop long' => [str_repeat('a', Prompt::LONGEST + 1), 'plus de 60000 signes'];
    }

    public function testATextThatLosesAVariableOrAWordTheCodeNeedsSaysSo(): void
    {
        $prompt = $this->discussion($this->prompts());

        self::assertSame([], $prompt->lossesOf('Aide {{prenom}} avec garder_note.'), 'une variable que le texte de départ ne pose pas ne manque pas');
        $losses = implode(' ', $prompt->lossesOf('Aide la personne.'));
        self::assertStringContainsString('« {{ prenom }} » n\'y est plus', $losses);
        self::assertStringContainsString('« garder_note » n\'y est plus', $losses);
    }

    public function testASavedTextThatUsesAVariableTheCodeNoLongerHasGivesWayToTheTextOfTheCode(): void
    {
        $before = $this->prompts();
        $this->editor($before)->save($this->discussion($before), 'Aide {{ prenom }} : garder_note.', 'compte-7');
        $after = new Prompts([new class implements \ArnaudMoncondhuy\Synapse\PromptList {
            public function prompts(): iterable
            {
                yield new Prompt('discussion', 'Consigne de la discussion', 'Aide la personne.', TestPurpose::Chat);
            }
        }], $this->store);

        self::assertSame('Aide la personne.', $after->text('discussion'));
    }

    public function testSavingTheSameTextWritesNothingAndSavingTheTextOfTheCodeGivesItBack(): void
    {
        $prompts = $this->prompts();
        $prompt = $this->discussion($prompts);
        $editor = $this->editor($prompts);

        self::assertNull($editor->save($prompt, str_replace("\n", "\r\n", TestPrompts::TEXT), 'compte-7'), 'un formulaire envoie ses fins de ligne à sa façon');
        self::assertNotNull($editor->save($prompt, 'Aide {{prenom}} : garder_note.', 'compte-7'));
        self::assertNull($editor->save($prompt, "Aide {{prenom}} : garder_note.\n", 'compte-7'));
        self::assertNull($editor->save($prompt, TestPrompts::TEXT, 'compte-7')->text ?? null);
        self::assertNull($prompts->saved($prompt), 'la consigne suit de nouveau le code');
    }

    public function testALongReasonIsCutToWhatTheTableHolds(): void
    {
        $prompts = $this->prompts();
        $version = $this->editor($prompts)->save($this->discussion($prompts), 'Aide {{ prenom }}, garder_note.', 'compte-7', str_repeat('é', 600));

        self::assertSame(500, mb_strlen((string) $version?->note));
    }

    public function testSavingAgainAfterTheCodeChangedTakesNoteOfItsNewText(): void
    {
        $before = $this->prompts();
        $this->editor($before)->save($this->discussion($before), 'Aide {{prenom}} : garder_note.', 'compte-7');
        $after = $this->prompts('Aide bien {{prenom}} avec garder_note.');
        $prompt = $this->discussion($after);
        self::assertNotSame($prompt->text, $after->saved($prompt)?->origin);

        self::assertNotNull($this->editor($after)->save($prompt, 'Aide {{prenom}} : garder_note.', 'compte-7'));
        self::assertSame($prompt->text, $after->saved($prompt)?->origin);
    }

    public function testTheLogNamesAConsigneInOnePieceAndItsLongValuesApart(): void
    {
        $brief = new Brief();
        $prompts = $this->prompts('{{ prenom }} écrit ses notes, et {{ prenom }} les relit avec garder_note. {{ faits }} Réponds brièvement.', $brief);
        $facts = $brief->part('Les faits connus', "- elle a un chat\n- elle habite à la campagne", 2);

        $reading = $brief->readIn([$prompts->text('discussion', ['prenom' => 'Zoé', 'faits' => $facts])]);

        self::assertSame(['Consigne de la discussion', 'Les faits connus'], array_map(static fn (BriefPiece $piece): string => $piece->name, $reading->pieces), 'un prénom reste dans la phrase, un morceau déjà nommé garde son nom');
        self::assertSame(2, $reading->pieces[1]->count);
        self::assertSame(0, $reading->undescribed);
    }

    public function testAConsigneWhoseOwnTextCouldNotServeOrIsDeclaredTwiceIsRefusedInTheCode(): void
    {
        foreach ([
            static fn (): Prompt => new Prompt('a', 'A', 'Bonjour {{ prenom }}', TestPurpose::Chat),
            static fn (): Prompt => new Prompt('a', 'A', 'Bonjour', TestPurpose::Chat, keeps: ['garder_note']),
            static fn (): Prompt => new Prompt('Avec espace', 'A', 'Bonjour', TestPurpose::Chat),
            static fn (): Prompt => new Prompt('a', 'A', 'Bonjour', []),
            static fn (): PromptVariable => new PromptVariable('Prénom', 'le prénom', 'Zoé'),
        ] as $wrong) {
            try {
                $wrong();
                self::fail('la déclaration aurait dû être refusée');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            new Prompts([new TestPrompts(), new TestPrompts()], $this->store)->all();
            self::fail('la même consigne est passée deux fois');
        } catch (\LogicException $refused) {
            self::assertStringContainsString('déclarée deux fois', $refused->getMessage());
        }
    }

    public function testAConsigneNamesTheTasksThatSendItWhenSeveralShareAPurpose(): void
    {
        $everywhere = new Prompt('a', 'A', 'Bonjour', TestPurpose::Chat);
        $one = new Prompt('b', 'B', 'Bonsoir', TestPurpose::Chat, tasks: ['reveil']);

        self::assertTrue($everywhere->leavesWith(TestPurpose::Chat, 'chat'));
        self::assertTrue($one->leavesWith(TestPurpose::Chat, 'reveil'));
        self::assertFalse($one->leavesWith(TestPurpose::Chat, 'chat'));
        self::assertFalse($one->leavesWith(TestPurpose::Chat), 'sans tâche déclarée, rien ne dit qu\'elle part');
        self::assertFalse($everywhere->leavesWith(TestPurpose::Sorting, 'chat'));
    }

    public function testTheChangesBetweenTwoTextsShowOnlyTheirLinesAndThoseAround(): void
    {
        $kinds = static fn (string $before, string $after): array => array_map(static fn (array $line): string => $line['kind'][0].':'.$line['text'], TextDiff::between($before, $after));

        self::assertSame([], $kinds("a\nb", "a\nb"));
        self::assertSame(['s:', 's:3', 's:4', 'r:5', 'a:cinq', 's:6', 's:7', 's:'], $kinds("1\n2\n3\n4\n5\n6\n7\n8\n9", "1\n2\n3\n4\ncinq\n6\n7\n8\n9"));
        self::assertSame(['s:a', 'a:b', 's:a'], $kinds("a\na", "a\nb\na"));
        self::assertSame(['r:a', 'a:b'], $kinds('a', 'b'));
        self::assertCount(4_000, TextDiff::between(implode("\n", range(1, 2_000)), implode("\n", range(3_001, 5_000))), 'deux longs textes sans rien en commun se montrent en bloc');
    }

    private function prompts(string $text = TestPrompts::TEXT, ?Brief $brief = null): Prompts
    {
        return new Prompts([new TestPrompts($text)], $this->store, $brief);
    }

    private function discussion(Prompts $prompts): Prompt
    {
        return $prompts->find('discussion') ?? throw new \LogicException();
    }

    private function editor(Prompts $prompts): PromptEditor
    {
        return new PromptEditor($prompts, $this->store, $this->clock);
    }
}
