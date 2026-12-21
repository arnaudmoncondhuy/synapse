<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\Agent\Trial\FieldExpectation;
use ArnaudMoncondhuy\Synapse\Agent\Trial\FormattedBench;
use ArnaudMoncondhuy\Synapse\Agent\Trial\FormattedCase;
use ArnaudMoncondhuy\Synapse\Bridge\Console\BenchCommand;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\TrialCall;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Le banc des appels à format fixe, joué en répétition et jugé champ par champ, sans IA.
 */
final class FormattedBenchTest extends TestCase
{
    private string $answer = '{}';

    /** @var list<string> */
    private array $models = [];

    /** @var list<array<string, mixed>> */
    private array $options = [];

    public function testAFixedFormatCallOfTheApplicationIsPlayedInRehearsalAndJudgedFieldByField(): void
    {
        $this->answer = '{"title": "Appeler le garage", "due": "2026-12-26", "kind": "appel"}';
        $log = new InMemoryCallLog();
        [$gateway, $clock] = $this->gateway($log);
        $reader = new NoteReader($gateway);
        $bench = new FormattedBench($gateway, $log, $this->settings, [$reader], $clock);
        $case = new FormattedCase('Une note datée', [
            new FieldExpectation('title', contains: ['garage'], absent: ['vendredi']),
            new FieldExpectation('due', atMost: '+7 days', atLeast: 'today', empty: false),
            new FieldExpectation('kind', equals: 'Appel'),
            new FieldExpectation('place', empty: true),
        ], call: 'read_note', input: ['text' => 'Rappeler le garage vendredi']);

        $runs = $bench->play([$case], [null, 'other']);

        self::assertSame([[], []], array_map(static fn ($run): array => $run->gaps, $runs), 'chaque champ vaut ce qu\'il doit');
        self::assertSame(['m', 'other'], $this->models, 'le banc force le modèle à essayer, par le contexte que l\'appel passe à la porte');
        self::assertSame([true, true], array_map(static fn (CallContext $context): bool => $context->rehearsal, $reader->contexts), 'en répétition');
        self::assertSame(['Rappeler le garage vendredi'], array_values(array_unique(array_map(static fn (array $input): mixed => $input['text'] ?? null, $reader->inputs))));
        self::assertGreaterThan(0, $runs[0]->cost->micros, 'le coût se lit au journal, par le passage');
        self::assertNotSame($reader->contexts[0]->run, $reader->contexts[1]->run, 'un passage par modèle');

        $this->answer = '{"title": "Appeler le garage vendredi", "due": "2027-02-01", "kind": "achat", "place": "Garage"}';
        $gaps = $bench->play([$case])[0]->gaps;

        self::assertSame([
            '« title » dit « vendredi »',
            '« due » (« 2027-02-01 ») tombe après « +7 days »',
            '« kind » vaut « achat », pas « Appel »',
            '« place » n\'est pas vide : Garage',
        ], $gaps);
    }

    public function testACallWrittenInTheCaseAsksForItsFormatAndAnUnknownCallSaysSo(): void
    {
        $this->answer = "```json\n{\"lang\": \"fr\"}\n```";
        $log = new InMemoryCallLog();
        [$gateway, $clock] = $this->gateway($log);
        $bench = new FormattedBench($gateway, $log, $this->settings, [], $clock);
        $format = ['type' => 'object', 'properties' => ['lang' => ['type' => 'string']], 'required' => ['lang'], 'additionalProperties' => false];

        $run = $bench->play([new FormattedCase('La langue', [new FieldExpectation('lang', equals: 'fr')], purpose: TestPurpose::Sorting, instructions: 'Dis la langue du texte.', message: 'Bonjour à tous', format: $format)])[0];

        self::assertSame([], $run->gaps);
        self::assertSame('json_schema', $this->options[0]['response_format']['type'] ?? null);
        self::assertSame($format, $this->options[0]['response_format']['json_schema']['schema'] ?? null);

        $unknown = $bench->play([new FormattedCase('Inconnu', [new FieldExpectation('x', empty: true)], call: 'nope')])[0];
        self::assertSame(['l\'appel n\'a pas abouti : aucun appel de l\'application ne s\'appelle « nope »'], $unknown->gaps);
    }

    public function testTheBenchFileWritesAFixedFormatCaseWithItsFieldsDatesIncluded(): void
    {
        $cases = BenchCommand::casesIn(<<<'YAML'
            - nom: Une note datée
              appel: read_note
              entree: {text: "Rappeler le garage, le 2026-12-24"}
              attendu:
                champs:
                  title: {contient: [garage], sans: [rappeler]}
                  due: {au_plus: 2026-12-31, vide: false}
                  kind: appel
                  place: ~
            - nom: Une question
              usage: chat
              message: Où en est le dossier ?
              attendu: {dit: [dossier]}
            YAML, TestPurpose::class);

        self::assertCount(2, $cases);
        $case = $cases[0];
        self::assertInstanceOf(FormattedCase::class, $case);
        self::assertSame('read_note', $case->call);
        self::assertSame(['text' => 'Rappeler le garage, le 2026-12-24'], $case->input);
        self::assertSame('2026-12-31', $case->fields[1]->atMost, 'une date écrite sans guillemets reste une date');
        self::assertSame('appel', $case->fields[2]->equals);
        self::assertTrue($case->fields[3]->empty, 'un champ attendu nul doit être vide');

        $this->expectException(\UnexpectedValueException::class);
        BenchCommand::casesIn("- nom: Faux\n  appel: read_note\n  attendu: {champs: {title: {peut-etre: x}}}\n", TestPurpose::class);
    }

    private InMemorySettingsStore $settings;

    /**
     * @return array{Gateway, MockClock}
     */
    private function gateway(InMemoryCallLog $log): array
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];
        $this->settings = new InMemorySettingsStore();
        $this->settings->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => $price], 'other' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => $price]],
        ])));
        $client = new MockModelClient(function (Model $model, array|string $payload, array $options): TextResult {
            $this->models[] = $model->getName();
            $this->options[] = $options;
            $result = new TextResult($this->answer);
            $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 1000, completionTokens: 100));

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $clock = new MockClock('2026-12-21 10:00:00');

        return [new Gateway($this->settings, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $clock), $log, $clock), $clock];
    }
}

/**
 * Un appel de l'application qui lit une note et rend ses champs.
 */
final class NoteReader implements TrialCall
{
    /** @var list<CallContext> */
    public array $contexts = [];

    /** @var list<array<string, mixed>> */
    public array $inputs = [];

    public function __construct(
        private readonly Gateway $gateway,
    ) {
    }

    public function name(): string
    {
        return 'read_note';
    }

    public function call(array $input, CallContext $context): ?array
    {
        $this->contexts[] = $context;
        $this->inputs[] = $input;
        $content = $this->gateway->ask(TestPurpose::Sorting, new MessageBag(), [], $context)->getContent();
        $fields = json_decode(\is_string($content) ? $content : '', true);

        return \is_array($fields) ? $fields : null;
    }
}
