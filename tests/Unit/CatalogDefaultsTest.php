<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Editing\CatalogDefaults;
use ArnaudMoncondhuy\Synapse\Editing\Declaration;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\Editing\MissingSettings;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\SettingsRejected;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * La famille et les prix d'un modèle du catalogue sont facultatifs dans les réglages, tant que le
 * prix du catalogue est sûr.
 */
final class CatalogDefaultsTest extends TestCase
{
    private const array PLATFORMS = ['synapse.platform.vertexai', 'synapse.platform.ovh', 'ai.platform.anthropic', 'p'];

    private InMemorySettingsStore $store;

    private SettingsEditor $editor;

    protected function setUp(): void
    {
        $this->store = new InMemorySettingsStore();
        $this->editor = new SettingsEditor($this->store, TestPurpose::class, self::PLATFORMS, new MockClock('2026-12-26 10:00:00'));
    }

    public function testAModelOfTheCatalogueIsSavedWithItsFamilyAndItsPricesWithoutTheApplicationWritingThem(): void
    {
        $version = $this->editor->save(self::document(['platform' => 'synapse.platform.ovh', 'region' => 'eu'], 'gpt-oss-120b', 'EUR'), 'compte-7');
        $model = $version->document['models']['gpt-oss-120b'];

        self::assertSame('openai', $model['family']);
        self::assertCount(1, $model['prices']);
        self::assertSame(['2026-01-01', 'EUR', 0.08, 0.08, 0.40], [$model['prices'][0]['since'], $model['prices'][0]['currency'], $model['prices'][0]['input'], $model['prices'][0]['cache_read'], $model['prices'][0]['output']]);
        self::assertSame('gpt-oss-120b', $version->settings()->route(Role::Light)?->model, 'la version se relit seule');
        self::assertSame([], $this->editor->faultsOfCurrent());

        $named = $this->editor->save(self::document(['model' => 'claude-opus-5-6', 'platform' => 'ai.platform.anthropic', 'region' => 'global'], 'puissant'), 'compte-7')->document['models']['puissant'];

        self::assertSame(['claude', 'USD', 4.0, 20.0, 5.0, 0.2, 10.0], [$named['family'], $named['prices'][0]['currency'], $named['prices'][0]['input'], $named['prices'][0]['output'], $named['prices'][0]['cache_write'], $named['prices'][0]['cache_read'], $named['prices'][0]['search']]);
    }

    public function testThePriceTakenFromTheCatalogueIsWrittenInTheVersionSoThatALaterCatalogueNeverChangesIt(): void
    {
        $given = self::document(['platform' => 'synapse.platform.ovh', 'region' => 'eu'], 'gpt-oss-20b', 'EUR');
        $version = $this->editor->save($given, 'console:deploy');

        self::assertSame($version->document, $this->editor->save($version->document, 'console:deploy')->document, 'ce qui s\'exporte se réimporte à l\'identique');

        $cheaper = $version->document;
        $cheaper['models']['gpt-oss-20b']['prices'][0]['input'] = 0.01;
        $current = $this->editor->save($cheaper, 'compte-7');
        self::assertSame(0.01, $current->document['models']['gpt-oss-20b']['prices'][0]['input'], 'un prix déjà écrit ne revient pas à celui du catalogue');
        self::assertSame([], MissingSettings::merge($given, $current->document, $this->store->history())['added'], 'un fichier qui ne dit pas les prix ne touche pas à ceux qui sont écrits');
    }

    public function testWhatTheApplicationWritesWinsOverTheCatalogue(): void
    {
        $price = ['since' => '2026-02-01', 'currency' => 'USD', 'input' => 7.0, 'output' => 9.0];
        $model = $this->editor->save(self::document(['platform' => 'p', 'region' => 'global', 'family' => 'openai', 'prices' => [$price]], 'claude-opus-5'), 'compte-7')->document['models']['claude-opus-5'];

        self::assertSame('openai', $model['family']);
        self::assertCount(1, $model['prices']);
        self::assertSame([7.0, 9.0, 0.0], [$model['prices'][0]['input'], $model['prices'][0]['output'], $model['prices'][0]['search']], 'un prix écrit ne se mélange pas à celui du catalogue');

        $emptied = $this->refused(['platform' => 'p', 'region' => 'global', 'prices' => []], 'claude-opus-5');
        self::assertStringContainsString('n\'a aucun prix', $emptied);
        self::assertStringContainsString('retirer la ligne « prices »', $emptied);
    }

    /**
     * @param array<string, mixed> $model
     */
    #[DataProvider('unsurePrices')]
    public function testAPriceTheCatalogueIsNotSureOfStaysToBeWrittenAndTheRefusalSaysWhy(string $name, array $model, string $why): void
    {
        $refusal = $this->refused($model, $name);

        self::assertStringContainsString(\sprintf('Le modèle « %s » n\'a aucun prix', $name), $refusal);
        self::assertStringContainsString($why, $refusal);
        self::assertStringContainsString('Écrire sous « prices » le prix que le fournisseur facture', $refusal);

        $price = ['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 2.0];
        $saved = $this->editor->save(self::document($model + ['prices' => [$price]], $name), 'compte-7');
        self::assertSame(KnownModels::find($name)?->family, $model['family'] ?? $saved->document['models'][$name]['family'], 'la famille, elle, est connue');
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function unsurePrices(): iterable
    {
        yield 'une autre région, plus chère' => ['gemini-4-hydrogen', ['platform' => 'synapse.platform.vertexai', 'region' => 'eu'], 'depuis la région « global » seulement'];
        yield 'une région non dite' => ['claude-opus-5', ['platform' => 'ai.platform.anthropic'], 'ne disent pas la leur'];
        yield 'une autre plateforme' => ['gpt-oss-120b', ['platform' => 'p', 'region' => 'eu'], 'que par la plateforme « synapse.platform.ovh »'];
        yield 'un prix qui monte avec la longueur' => ['claude-haiku-5-5', ['platform' => 'ai.platform.anthropic', 'region' => 'global'], 'au-delà, 0,50 USD en lecture'];
        yield 'un prix qui double pour l\'audio' => ['gemini-3.1-flash-lite', ['platform' => 'synapse.platform.vertexai', 'region' => 'global'], 'l\'audio envoyé se paie 0,50 USD'];
    }

    public function testAPriceIsNotTakenForAModelServedInAnotherFamily(): void
    {
        self::assertStringContainsString('que dans la famille « claude »', $this->refused(['platform' => 'p', 'region' => 'global', 'family' => 'openai'], 'claude-opus-5'));
    }

    public function testAPriceTakenFromTheCatalogueStillNeedsTheRateOfItsCurrency(): void
    {
        $document = self::document(['platform' => 'ai.platform.anthropic', 'region' => 'global'], 'claude-opus-5', 'EUR');

        self::assertStringContainsString('est payé en USD, et aucun taux ne ramène cette monnaie en EUR', $this->refusalOf($document));
        self::assertSame('USD', $this->editor->save($document + ['exchange_rates' => ['USD' => 0.92]], 'compte-7')->document['models']['claude-opus-5']['prices'][0]['currency']);
    }

    public function testAModelTheCatalogueDoesNotKnowStillSaysItsFamilyAndItsPrices(): void
    {
        self::assertStringContainsString('"family" under "settings.models.inconnu" must be configured', $this->refused(['platform' => 'p', 'region' => 'global'], 'inconnu'));
        self::assertStringEndsWith('chacun de ses appels serait compté à zéro.', $this->refused(['platform' => 'p', 'region' => 'global', 'family' => 'openai'], 'inconnu'));
    }

    public function testSettingsAlreadySavedAreReadAsTheyAre(): void
    {
        $document = $this->editor->save(self::document(['platform' => 'synapse.platform.ovh', 'region' => 'eu'], 'gpt-oss-20b', 'EUR'), 'compte-7')->document;
        $document['models']['gpt-oss-20b']['prices'] = [];
        $this->store->add(new SettingsVersion('v2', new \DateTimeImmutable('2026-12-26 11:00:00'), 'compte-7', null, $document));

        self::assertStringContainsString('n\'a aucun prix', implode("\n", $this->editor->faultsOfCurrent()), 'le contrôle juge ce qui est écrit, sans le compléter');
    }

    public function testTheDeclarationIsJudgedWithWhatTheCatalogueCompletes(): void
    {
        $judge = static fn (array $model): string => implode("\n", Declaration::check(self::document($model, 'gpt-oss-120b', 'EUR'), TestPurpose::class, self::PLATFORMS, [], new \DateTimeImmutable('2026-12-26'))['faults']);

        self::assertStringNotContainsString('aucun prix', $judge(['platform' => 'synapse.platform.ovh', 'region' => 'eu']));
        self::assertStringNotContainsString('family', $judge(['platform' => 'synapse.platform.ovh', 'region' => 'eu']));
        self::assertStringContainsString('aucun prix', $judge(['platform' => 'p', 'region' => 'eu']));
    }

    public function testWhatIsTakenFromTheCatalogueIsTold(): void
    {
        self::assertSame(
            ['« claude-opus-5 », pris au catalogue : famille claude, 5 USD l\'envoi et 25 USD la réponse par million de tokens, 10 USD les mille recherches sur internet.'],
            CatalogDefaults::told(self::document(['platform' => 'ai.platform.anthropic', 'region' => 'global'], 'claude-opus-5')),
        );
        self::assertSame([], CatalogDefaults::told(['models' => ['inconnu' => ['platform' => 'p'], 'malforme' => 'x']]));
        self::assertSame([], CatalogDefaults::told(['models' => 'x']));
    }

    /**
     * @param array<string, mixed> $model
     */
    private function refused(array $model, string $name): string
    {
        return $this->refusalOf(self::document($model, $name));
    }

    /**
     * @param array<string, mixed> $document
     */
    private function refusalOf(array $document): string
    {
        try {
            $this->editor->save($document, 'compte-7');
        } catch (SettingsRejected $refusal) {
            return implode("\n", $refusal->faults);
        }

        self::fail('L\'enregistrement doit être refusé.');
    }

    /**
     * @param array<string, mixed> $model
     *
     * @return array<string, mixed>
     */
    private static function document(array $model, string $name, string $currency = 'USD'): array
    {
        return [
            'currency' => $currency,
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => $name], 'standard' => ['model' => $name], 'strong' => ['model' => $name]],
            'models' => [$name => $model],
        ];
    }
}
