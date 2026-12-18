<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Agent\PersonQuestion;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\BusyTimes;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ImageStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMissingReports;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\DrawingPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\KeptImages;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tool\AskPersonTool;
use ArnaudMoncondhuy\Synapse\Tool\FindFreeSlotsTool;
use ArnaudMoncondhuy\Synapse\Tool\FreeSlots;
use ArnaudMoncondhuy\Synapse\Tool\GenerateImageTool;
use ArnaudMoncondhuy\Synapse\Tool\GuideBook;
use ArnaudMoncondhuy\Synapse\Tool\ReadGuideTool;
use ArnaudMoncondhuy\Synapse\Tool\ReportMissingTool;
use ArnaudMoncondhuy\Synapse\Tool\WorkingHours;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

final class CommonToolsTest extends TestCase
{
    private string $guides;

    protected function setUp(): void
    {
        $this->guides = sys_get_temp_dir().'/synapse-guides-'.bin2hex(random_bytes(4));
        mkdir($this->guides);
        file_put_contents($this->guides.'/write-a-quote.md', "# Quand la personne demande un devis\n\n1. Retrouver le client.\n");
        file_put_contents($this->guides.'/plan-a-visit.md', "# Quand la personne veut fixer un rendez-vous\n");
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->guides);
    }

    public function testTheGuideToolListsTheGuidesThenOpensOne(): void
    {
        $tool = new ReadGuideTool(new GuideBook($this->guides));

        self::assertSame("Les fiches de méthode :\n- plan-a-visit : Quand la personne veut fixer un rendez-vous\n- write-a-quote : Quand la personne demande un devis", $tool());
        self::assertStringContainsString('1. Retrouver le client.', $tool('write-a-quote'));
        self::assertStringContainsString('Aucune fiche ne s\'appelle « ../secret »', $tool('../secret'));
    }

    public function testTheQuestionToolGivesTheQuestionAsTheAnswer(): void
    {
        self::assertSame('Pour quel jour ?', new AskPersonTool()('  Pour quel jour ? '));
    }

    public function testAQuestionOffersAtMostFourShortDistinctChoices(): void
    {
        self::assertSame(['Oui', 'Non', 'Plus tard', 'Jamais'], PersonQuestion::choicesOf([' Oui ', 'Non', 'Oui', '', 12, str_repeat('long ', 20), 'Plus tard', 'Jamais', 'Encore']));
        self::assertSame([], PersonQuestion::choicesOf('Oui'));
    }

    public function testWhatTheModelMissedIsNotedWithoutItsSecretsAndWithTheAnswerItCameFrom(): void
    {
        $reports = new InMemoryMissingReports();
        $scope = new RunScope();
        $tool = new ReportMissingTool($reports, $scope, new MockClock('2026-12-17 10:00:00'));

        $scope->during(TestPurpose::Chat, new CallContext('compte-7', null, 'run-1'), static fn () => $tool('Un outil pour lire le wifi, mdp : Tr0ub4dor!42'));

        $report = $reports->latest()[0];
        self::assertSame('Un outil pour lire le wifi, mdp : •••', $report->text);
        self::assertSame(['chat', 'compte-7', 'run-1'], [$report->purpose, $report->account, $report->run]);
    }

    public function testFreeSlotsAreTheWorkingHoursLessWhatIsTakenAndWhatHasPassed(): void
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable($time, $paris);
        $hours = new WorkingHours($paris, [1, 2, 3, 4, 5], '09:00', '12:00');

        // Du vendredi 18 au lundi 21 décembre 2026 ; il est 9 h 30 le vendredi.
        $slots = FreeSlots::between($at('2026-12-18'), $at('2026-12-21 23:59'), $hours, [
            [$at('2026-12-18 10:00'), $at('2026-12-18 10:40')],
            [$at('2026-12-21 09:00'), $at('2026-12-21 11:30')],
        ], 30, $at('2026-12-18 09:30'));

        self::assertSame([
            ['2026-12-18 09:30', '2026-12-18 10:00'],
            ['2026-12-18 10:40', '2026-12-18 12:00'],
            ['2026-12-21 11:30', '2026-12-21 12:00'],
        ], array_map(static fn (array $slot): array => [$slot[0]->format('Y-m-d H:i'), $slot[1]->format('Y-m-d H:i')], $slots));
    }

    public function testAFreeSlotOfTodayStartsOnTheNextQuarterHourNotOnTheMinuteItIsNow(): void
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable($time, $paris);
        $hours = new WorkingHours($paris, [1, 2, 3, 4, 5], '09:00', '12:00');

        $slots = FreeSlots::between($at('2026-12-18'), $at('2026-12-18 23:59'), $hours, [], 30, $at('2026-12-18 10:23:41'));

        self::assertSame('10:30', $slots[0][0]->setTimezone($paris)->format('H:i'));
    }

    public function testTheSlotToolAsksTheApplicationsAgendaAndSaysWhenNothingIsFree(): void
    {
        $busy = new class implements BusyTimes {
            public function between(\DateTimeImmutable $from, \DateTimeImmutable $to): array
            {
                return [[$from, $to]];
            }
        };
        $tool = new FindFreeSlotsTool($busy, new WorkingHours(new \DateTimeZone('Europe/Paris')), new MockClock('2026-12-17 08:00:00'));

        self::assertSame('Aucun créneau libre de 60 minutes entre le 21/12/2026 et le 22/12/2026.', $tool('2026-12-21', '2026-12-22'));
        self::assertSame('Les jours se donnent en AAAA-MM-JJ, le premier avant le dernier.', $tool('22/12/2026', '2026-12-21'));
    }

    public function testAnImageIsDrawnThroughTheGatewayAndKeptByTheApplication(): void
    {
        $client = new MockModelClient(static fn () => new MultiPartResult([new TextResult('Voici.'), new BinaryResult('PNG-BYTES', 'image/png')]));
        $store = new class implements ImageStore {
            /** @var list<array{string, string, string}> */
            public array $kept = [];

            public function keep(string $bytes, string $mimeType, string $prompt): string
            {
                $this->kept[] = [$bytes, $mimeType, $prompt];

                return 'image-1';
            }
        };
        $log = new InMemoryCallLog();

        $said = $this->drawingTool($client, $store, $log)('Un phare sous la pluie');

        self::assertSame([['PNG-BYTES', 'image/png', 'Un phare sous la pluie']], $store->kept);
        self::assertStringContainsString('Image créée (image-1)', $said);
        self::assertSame(['TEXT', 'IMAGE'], $client->getCalls()[0]['options']['generationConfig']['responseModalities']);
        self::assertSame('drawing', $log->last()?->purpose);
    }

    public function testAnImageDrawnDuringAConversationGoesToTheImageRoleWhateverPaceOrModelTheConversationChose(): void
    {
        $client = new MockModelClient(static fn () => new BinaryResult('PNG-BYTES', 'image/png'));
        $log = new InMemoryCallLog();
        $tool = $this->drawingTool($client, new KeptImages(), $log, $scope = new RunScope());

        $said = $scope->during(DrawingPurpose::Drawing, new CallContext('anne', pace: 'rapide', quick: true, model: 'texte'), static fn (): string => $tool('Un phare'));

        self::assertStringContainsString('Image créée (image-1)', $said);
        self::assertSame('m', $log->last()?->model, 'la conversation parle au modèle de son allure, le dessin à celui du rôle image');
        self::assertSame('anne', $log->last()->account, 'le dessin reste compté au compte de la conversation');
    }

    public function testAnImageThatFailsIsSaidSimplyWithoutBreakingTheAnswer(): void
    {
        $client = new MockModelClient(static fn () => new TextResult('Je ne dessine pas.'));
        $store = new class implements ImageStore {
            public function keep(string $bytes, string $mimeType, string $prompt): string
            {
                throw new \LogicException('Rien à ranger.');
            }
        };

        self::assertSame('Le modèle n\'a pas rendu d\'image. Dis-le simplement à la personne.', $this->drawingTool($client, $store, new InMemoryCallLog())('Un phare'));
    }

    private function drawingTool(MockModelClient $client, ImageStore $store, InMemoryCallLog $log, RunScope $scope = new RunScope()): GenerateImageTool
    {
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $settings = new InMemorySettingsStore();
        $settings->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['standard' => ['model' => 'm'], 'light' => ['model' => 'texte'], 'image' => ['model' => 'm']],
            'models' => [
                'm' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 30.0]]],
                'texte' => ['platform' => 'mock', 'family' => 'claude', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 5.0]]],
            ],
            'paces' => ['rapide' => ['label' => 'Rapide', 'role' => 'light']],
        ])));
        $clock = new MockClock('2026-12-17 10:00:00');
        $gateway = new Gateway($settings, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $clock), $log, $clock);

        return new GenerateImageTool($gateway, DrawingPurpose::Drawing, $store, $scope);
    }
}
