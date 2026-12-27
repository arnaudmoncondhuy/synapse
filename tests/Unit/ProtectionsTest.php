<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\Safeguards;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

final class ProtectionsTest extends TestCase
{
    private const array OWN = ['search_after_mail' => ['label' => 'Recherche après un mail', 'description' => 'Plus de recherche après un mail.']];

    public function testEveryProtectionIsActiveUntilTheSettingsSwitchItOff(): void
    {
        foreach ([null, [], ['protections' => []], ['protections' => ['contacts' => 'on']]] as $document) {
            $protections = $this->protections($document);

            foreach (Protection::cases() as $protection) {
                self::assertTrue($protections->active($protection), $protection->value);
            }

            self::assertTrue($protections->active('search_after_mail'));
        }

        foreach ([...array_map(static fn (Protection $protection): string => $protection->value, Protection::cases()), 'search_after_mail'] as $off) {
            $all = $this->protections(['protections' => [$off => 'off']])->all();

            self::assertSame([$off], array_keys(array_filter($all, static fn (array $protection): bool => !$protection['active'])), 'couper l\'une ne touche pas les autres');
        }
    }

    public function testSettingsThatCannotBeReadLeaveEveryProtectionActive(): void
    {
        $store = $this->createStub(SettingsStore::class);
        $store->method('current')->willThrowException(new \RuntimeException('La table n\'existe pas.'));

        self::assertTrue(new Protections($store)->active(Protection::PrivateSearch));
    }

    public function testAskingForAProtectionNobodyDeclaresIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Aucune protection ne s\'appelle « search_after_email »');

        $this->protections([])->active('search_after_email');
    }

    public function testTheListGivesThePackageProtectionsThenThoseOfTheApplicationEachWithItsLabelAndItsRisk(): void
    {
        $all = $this->protections([])->all();

        self::assertSame(['private_search', 'outside_approval', 'contacts', 'safeguards', 'search_after_mail'], array_keys($all));
        self::assertSame('Recherche après un mail', $all['search_after_mail']['label']);

        foreach (Protection::cases() as $protection) {
            self::assertStringContainsString('Coupée, ', $all[$protection->value]['description'], 'ce que l\'on risque se lit');
        }
    }

    public function testAProtectionIsOnlyOnOrOff(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        SettingsSchema::normalize(['protections' => ['contacts' => 'choice'], 'roles' => ['light' => ['model' => 'm']], 'models' => ['m' => ['platform' => 'p', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0]]]]]);
    }

    public function testATextOfTheApplicationThatKeptTheSentenceOnSearchesFollowsTheSettingsToo(): void
    {
        $own = "Mes règles.\n- ".Safeguards::PUBLIC_SEARCH;
        $private = $this->protections(['protections' => ['private_search' => 'off']]);

        self::assertStringContainsString("\n- ".Safeguards::PUBLIC_SEARCH, Safeguards::BLOCK, 'le bloc du paquet porte la phrase telle quelle');
        self::assertSame("Consigne.\n\n".$own, Safeguards::onto('Consigne.', $own, $this->protections([])));
        self::assertSame("Consigne.\n\nMes règles.\n- ".Safeguards::PRIVATE_SEARCH, Safeguards::onto('Consigne.', $own, $private));
        self::assertSame("Consigne.\n\nMes règles.\n- ".Safeguards::PRIVATE_SEARCH, Safeguards::onto("Consigne.\n\n".$own, $own, $private), 'une consigne qui les portait déjà aussi');
    }

    public function testTheSafeguardsAreNeverAddedTwiceWhateverSentenceOnSearchesTheyWerePosedWith(): void
    {
        $sentence = "\n- ".Safeguards::PUBLIC_SEARCH;
        $private = str_replace(Safeguards::PUBLIC_SEARCH, Safeguards::PRIVATE_SEARCH, Safeguards::BLOCK);

        foreach ([Safeguards::BLOCK, $private, str_replace($sentence, '', Safeguards::BLOCK)] as $posed) {
            $instructions = "Consigne.\n\n".$posed;

            self::assertSame("Consigne.\n\n".Safeguards::BLOCK, Safeguards::onto($instructions));
            self::assertSame("Consigne.\n\n".Safeguards::BLOCK, Safeguards::onto($instructions, protections: $this->protections([])));
            self::assertSame("Consigne.\n\n".$private, Safeguards::onto($instructions, protections: $this->protections(['protections' => ['private_search' => 'off']])));
            self::assertSame('Consigne.', Safeguards::onto($instructions, protections: $this->protections(['protections' => ['safeguards' => 'off']])));
        }
    }

    /**
     * @param array<string, mixed>|null $document
     */
    private function protections(?array $document): Protections
    {
        $store = new InMemorySettingsStore();

        if (null !== $document) {
            $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize($document + [
                'roles' => ['light' => ['model' => 'm']],
                'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]]]],
            ])));
        }

        return new Protections($store, self::OWN);
    }
}
