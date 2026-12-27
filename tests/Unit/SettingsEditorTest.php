<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\SettingsRejected;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class SettingsEditorTest extends TestCase
{
    private InMemorySettingsStore $store;

    private SettingsEditor $editor;

    protected function setUp(): void
    {
        $this->store = new InMemorySettingsStore();
        $this->editor = new SettingsEditor($this->store, TestPurpose::class, ['ai.platform.vertexai'], new MockClock('2026-12-17 10:00:00'));
    }

    public function testEachSavedVersionKeepsItsAuthorItsNoteAndTheWholeDocument(): void
    {
        $version = $this->editor->save(self::document(), 'compte-7', 'Premiers réglages');

        self::assertSame($version, $this->store->current());
        self::assertSame('compte-7', $version->author);
        self::assertSame('Premiers réglages', $version->note);
        self::assertSame('2026-12-17 10:00:00', $version->savedAt->format('Y-m-d H:i:s'));
        // Les valeurs par défaut sont écrites dans la version : elle se relit seule, sans le schéma.
        self::assertSame(0.0, $version->document['models']['gemini']['prices'][0]['cache_read']);
        self::assertSame('gemini', $version->settings()->route(Role::Light)?->model);
    }

    public function testSettingsThatWouldLeaveACallWithoutModelPriceOrRateAreRefusedWhenSaved(): void
    {
        $document = self::document();
        unset($document['roles']['strong']);
        $document['models']['gemini']['prices'][0]['currency'] = 'EUR';

        $refusal = self::refusalOf(fn () => $this->editor->save($document, 'compte-7'));

        self::assertCount(2, $refusal->faults);
        self::assertNull($this->store->current());
    }

    public function testAModelWithoutAPriceInForceTodayIsRefusedWhenSavedWhileSettingsAlreadyKeptStillRead(): void
    {
        $document = self::document();
        $document['models']['gemini']['prices'][0]['since'] = '2026-12-18';

        $refusal = self::refusalOf(fn () => $this->editor->save($document, 'compte-7'));

        self::assertCount(1, $refusal->faults);
        self::assertStringStartsWith('Le modèle « gemini » n\'a aucun prix en vigueur aujourd\'hui : le premier commence le 2026-12-18', $refusal->faults[0]);

        $kept = new SettingsVersion('v1', new \DateTimeImmutable(), 'compte-7', null, SettingsSchema::normalize($document));
        $this->store->add($kept);
        self::assertSame('gemini', $this->store->current()?->settings()->route(Role::Light)?->model, 'les réglages déjà gardés se lisent');
        self::assertCount(1, $this->editor->faultsOfCurrent(), 'le contrôle le dit');

        $document['models']['gemini']['prices'][0]['since'] = '2026-12-17';
        $document['models']['gemini']['prices'][] = ['since' => '2027-01-01'] + $document['models']['gemini']['prices'][0];
        self::assertCount(2, $this->editor->save($document, 'compte-7')->document['models']['gemini']['prices'], 'un prix à venir s\'ajoute à celui du jour, commencé ce matin compris');
    }

    public function testMalformedSettingsAreRefusedWithoutBeingWritten(): void
    {
        $document = self::document();
        $document['models']['gemini']['family'] = 'inconnue';

        $refusal = self::refusalOf(fn () => $this->editor->save($document, 'compte-7'));

        self::assertStringContainsString('inconnue', $refusal->faults[0]);
        self::assertNull($this->store->current());
    }

    public function testASettingOfTheWrongFormIsRefusedInFrenchWithItsHelp(): void
    {
        $document = self::document();
        $document['ceilings']['mcp_per_minute'] = 'abc';
        $wrong = self::refusalOf(fn () => $this->editor->save($document, 'compte-7'));
        $document['ceilings']['mcp_per_minute'] = 0;
        $small = self::refusalOf(fn () => $this->editor->save($document, 'compte-7'));

        self::assertStringStartsWith('« ceilings.mcp_per_minute » n\'a pas la bonne forme : un nombre entier est attendu. Le plus d', $wrong->faults[0]);
        self::assertStringStartsWith('« ceilings.mcp_per_minute » vaut au moins 1, pas 0.', $small->faults[0]);
    }

    public function testACeilingTooBigToBeCountedIsRefusedInFrench(): void
    {
        foreach ([1.0e13, \INF] as $amount) {
            $document = self::document();
            $document['ceilings']['daily'] = $amount;

            self::assertStringStartsWith('« ceilings.daily » vaut au plus 1 000 000 000, pas ', self::refusalOf(fn () => $this->editor->save($document, 'compte-7'))->faults[0]);
        }
    }

    public function testEveryVersionSaysWhoSavedIt(): void
    {
        self::refusalOf(fn () => $this->editor->save(self::document(), '  '));

        self::assertNull($this->store->current());
    }

    public function testGoingBackSavesAPastDocumentAgainAndKeepsTheWholeHistory(): void
    {
        $first = $this->editor->save(self::document(), 'compte-7');
        $raised = self::document();
        $raised['models']['gemini']['prices'][0]['input'] = 5.0;
        $this->editor->save($raised, 'compte-8');

        $back = $this->editor->save($first->document, 'compte-7', 'Retour à la première version');

        self::assertSame($first->document, $back->document);
        self::assertNotSame($first->id, $back->id);
        self::assertSame(['compte-7', 'compte-8', 'compte-7'], array_map(static fn (SettingsVersion $version): string => $version->author, array_reverse($this->store->history())));
    }

    public function testTheOptionToRunCodeIsKeptOnlyWhenCutOrLeftToEachPerson(): void
    {
        self::assertArrayNotHasKey('run_code', $this->editor->save(self::document(), 'compte-7')->document['features']);
        self::assertArrayNotHasKey('run_code', $this->editor->save([...self::document(), 'features' => ['run_code' => 'on']], 'compte-7')->document['features']);

        foreach (['off', 'choice'] as $mode) {
            self::assertSame($mode, $this->editor->save([...self::document(), 'features' => ['run_code' => $mode]], 'compte-7')->document['features']['run_code']);
        }
    }

    public function testTheOptionToReadPagesIsKeptOnlyWhenCutOrLeftToEachPerson(): void
    {
        self::assertArrayNotHasKey('browse_web', $this->editor->save(self::document(), 'compte-7')->document['features']);
        self::assertArrayNotHasKey('browse_web', $this->editor->save([...self::document(), 'features' => ['browse_web' => 'on']], 'compte-7')->document['features']);

        foreach (['off', 'choice'] as $mode) {
            self::assertSame($mode, $this->editor->save([...self::document(), 'features' => ['browse_web' => $mode]], 'compte-7')->document['features']['browse_web']);
        }
    }

    public function testTheDoctorJudgesTheCurrentSettingsAgainstTodaysCode(): void
    {
        self::assertSame(['Aucun réglage de l\'IA n\'est encore enregistré : en importer avec la commande synapse:settings:import.'], $this->editor->faultsOfCurrent());

        $this->editor->save(self::document(), 'compte-7');
        self::assertSame([], $this->editor->faultsOfCurrent());

        $narrower = new SettingsEditor($this->store, TestPurpose::class, [], new MockClock());
        self::assertStringContainsString('que l\'application n\'a pas branchée', implode("\n", $narrower->faultsOfCurrent()));
    }

    private static function refusalOf(\Closure $save): SettingsRejected
    {
        try {
            $save();
        } catch (SettingsRejected $refusal) {
            return $refusal;
        }

        self::fail('L\'enregistrement doit être refusé.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        $price = ['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0];

        return [
            'zones' => ['default' => 'any'],
            'roles' => [
                'light' => ['model' => 'gemini'],
                'standard' => ['model' => 'gemini'],
                'strong' => ['model' => 'gemini', 'thinking' => 'high'],
            ],
            'models' => [
                'gemini' => ['platform' => 'ai.platform.vertexai', 'family' => 'gemini', 'prices' => [$price]],
            ],
        ];
    }
}
