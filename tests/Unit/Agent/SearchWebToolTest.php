<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\SearchWordingToolbox;
use ArnaudMoncondhuy\Synapse\Agent\Wake\Waker;
use ArnaudMoncondhuy\Synapse\Agent\WebResearch;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureChoice;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\Schedule\DueTasks;
use ArnaudMoncondhuy\Synapse\Schedule\TaskBook;
use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\Schedule\WorkStep;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryConversations;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFeatureChoices;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryInitiatives;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryScheduledTasks;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryTaskPasses;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryToolChoices;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FixedPrivateNames;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestWake;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\ReadInboxTool;
use ArnaudMoncondhuy\Synapse\Tool\SearchWebTool;
use ArnaudMoncondhuy\Synapse\ToolChoice;
use ArnaudMoncondhuy\Synapse\ToolConsent;
use ArnaudMoncondhuy\Synapse\Work;
use ArnaudMoncondhuy\Synapse\WorkRules;
use ArnaudMoncondhuy\Synapse\WorkState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Une réponse qui porte du privé ne cherche pas elle-même : elle demande la recherche par l'outil,
 * qui ne fait partir que ses propres mots.
 */
final class SearchWebToolTest extends TestCase
{
    /** @var list<array{payload: mixed, options: array<string, mixed>}> */
    private array $calls = [];

    private bool $withSearch = true;

    /** @var array<string, mixed> */
    private array $settings = [];

    private InMemoryToolChoices $choices;

    private InMemoryFeatureChoices $features;

    private MockClock $clock;

    private Gateway $gateway;

    private Ceilings $ceilings;

    private InMemorySettingsStore $store;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-21 10:00:00');
        $this->choices = new InMemoryToolChoices();
        $this->features = new InMemoryFeatureChoices();
    }

    public function testAnAnswerThatCarriesPrivateWordsNeverSearchesItselfButAsksForASearchThatReceivesOnlyItsOwnWords(): void
    {
        $assistant = $this->assistant([
            self::calls(['question' => 'Le prix du kWh en heures creuses', 'query' => 'tarif kWh heures creuses 2026']),
            new TextResult('{"summary": null, "sources": []}'),
            new TextResult('Je n\'ai rien trouvé de clair.'),
        ]);

        $answer = $assistant->answer(TestPurpose::Chat, new MessageBag(Message::forSystem('Tu aides Anne Martin, 12 rue des Lilas.'), Message::ofUser('Combien coûte le kWh la nuit ?')), new CallContext(account: 'anne'), [Capability::WebSearch]);

        self::assertSame('Je n\'ai rien trouvé de clair.', $answer->text());
        self::assertCount(3, $this->calls);
        self::assertArrayNotHasKey('server_tools', $this->calls[0]['options'], 'la réponse ne cherche jamais elle-même');
        self::assertContains(WebResearch::TOOL, self::offered($this->calls[0]), 'elle reçoit l\'outil à la place');

        $search = (string) json_encode($this->calls[1]['payload'], \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('tarif kWh heures creuses 2026', $search);
        self::assertStringNotContainsString('Anne', $search, 'ni la consigne, ni le fil');
        self::assertStringNotContainsString('Lilas', $search);
        self::assertStringNotContainsString('la nuit', $search);
        self::assertTrue((bool) ($this->calls[1]['options']['server_tools']['google_search'] ?? false), 'l\'appel à part cherche, lui');
        self::assertSame([], self::offered($this->calls[1]), 'et n\'a aucun outil');
    }

    public function testASearchAskedWithPrivateWordsIsRefusedToTheModelWhichReadsWhyAndNothingLeaves(): void
    {
        $assistant = $this->assistant([
            self::calls(['question' => 'Cadeau pour Anne Martin', 'query' => 'idée cadeau Anne Martin']),
            new TextResult('Je ne peux pas chercher avec son nom.'),
        ]);

        $assistant->answer(TestPurpose::Chat, new MessageBag(Message::ofUser('Une idée de cadeau ?')), new CallContext(account: 'anne'), [Capability::WebSearch]);

        self::assertCount(2, $this->calls, 'aucun appel ne cherche');
        self::assertStringContainsString('Recherche refusée : La question porte des mots qui ne sont pas publics', (string) json_encode($this->calls[1]['payload'], \JSON_UNESCAPED_UNICODE));
    }

    public function testTheSearchToolAsksForPublicWordsUnlessTheSettingsLetPrivateWordsLeave(): void
    {
        $said = function (array $protections): string {
            $before = \count($this->calls);
            $this->settings = ['protections' => $protections];
            $assistant = $this->assistant([
                self::calls(['question' => 'Qui appelle', 'query' => '06 12 34 56 78']),
                new TextResult('Je ne sais pas.'),
            ]);
            $assistant->answer(TestPurpose::Chat, new MessageBag(Message::ofUser('Qui m\'appelle ?')), new CallContext(account: 'anne'), [Capability::WebSearch]);
            $sent = \array_slice($this->calls, $before);
            self::assertCount(2, $sent, 'un numéro ne part jamais');

            return (string) json_encode($sent, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        };

        $public = $said([]);
        self::assertStringContainsString(WebResearch::PUBLIC_WORDS, $public);
        self::assertStringNotContainsString(WebResearch::PRIVATE_WORDS, $public);
        self::assertStringContainsString('Reformule-la avec des mots publics seulement', $public);

        $private = $said(['private_search' => 'off']);
        self::assertStringContainsString(WebResearch::PRIVATE_WORDS, $private);
        self::assertStringNotContainsString(WebResearch::PUBLIC_WORDS, $private);
        self::assertStringNotContainsString('mots publics', $private, 'rien ne lui demande plus des mots publics');
    }

    public function testAnAnswerThatMayNotSearchIsNotOfferedTheSearchTool(): void
    {
        $assistant = $this->assistant([new TextResult('Bonjour.')]);

        $assistant->answer(TestPurpose::Chat, new MessageBag(Message::ofUser('Bonjour')));

        self::assertNotContains(WebResearch::TOOL, self::offered($this->calls[0]));
        self::assertContains('look_up', self::offered($this->calls[0]));
    }

    public function testAStepOfAWorkIsOfferedTheSearchToolAndItsPrivateWordsStayOutOfTheSearch(): void
    {
        $outcome = $this->workStep([
            self::calls(['question' => 'Le prix du kWh en heures creuses', 'query' => 'tarif kWh heures creuses 2026']),
            new TextResult('{"summary": null, "sources": []}'),
            self::concluded(),
        ])->take(self::work());

        self::assertSame(WorkState::Done, $outcome->state);
        self::assertCount(3, $this->calls);
        self::assertContains(WebResearch::TOOL, self::offered($this->calls[0]));
        self::assertSame(self::offered($this->calls[0]), self::offered($this->calls[2]), 'les outils restent les mêmes jusqu\'au bout');
        self::assertArrayNotHasKey('server_tools', $this->calls[0]['options'], 'le pas ne cherche jamais lui-même');
        self::assertStringNotContainsString('Lilas', (string) json_encode($this->calls[1]['payload'], \JSON_UNESCAPED_UNICODE), 'ni la consigne, ni le travail');
        self::assertTrue((bool) ($this->calls[1]['options']['server_tools']['google_search'] ?? false));
    }

    public function testAStepSearchesOnlyWhenItsRulesLeaveTheToolIn(): void
    {
        $this->workStep([self::concluded()])->take(self::work(new WorkRules(tools: ['read_inbox'])));
        self::assertSame(['read_inbox', 'conclude'], self::offered($this->calls[0]));

        $this->workStep([self::concluded()])->take(self::work(new WorkRules(tools: [WebResearch::TOOL])));
        self::assertSame([WebResearch::TOOL, 'conclude'], self::offered($this->calls[1]));
    }

    public function testATaskPosedForLaterIsOfferedTheSearchToolToo(): void
    {
        $this->dueTasks([new TextResult('Rien de neuf.')])->run();

        self::assertCount(1, $this->calls);
        self::assertContains(WebResearch::TOOL, self::offered($this->calls[0]));
        self::assertArrayNotHasKey('server_tools', $this->calls[0]['options']);
    }

    public function testWithoutTheSearchToolNeitherAStepNorATaskMakesTheProviderSearch(): void
    {
        $this->withSearch = false;
        $this->workStep([self::concluded()])->take(self::work());
        $this->dueTasks([new TextResult('Rien de neuf.')])->run();

        self::assertCount(2, $this->calls);

        foreach ($this->calls as $call) {
            self::assertArrayNotHasKey('server_tools', $call['options'], 'le fournisseur aurait sous les yeux tout ce que porte l\'appel');
            self::assertNotContains(WebResearch::TOOL, self::offered($call));
        }
    }

    public function testASimpleWakeIsNotOfferedTheSearchTool(): void
    {
        new Waker($this->assistant([new TextResult('[rien]')]), new InMemoryInitiatives(), $this->clock, [new TestWake(['anne'])])->run(force: true);

        self::assertNotSame([], $this->calls);
        self::assertNotContains(WebResearch::TOOL, self::offered($this->calls[0]));
        self::assertArrayNotHasKey('server_tools', $this->calls[0]['options']);
    }

    #[DataProvider('closed')]
    public function testASearchThePersonOrTheSettingsCloseIsOfferedToNoStepNorTask(?ToolConsent $consent, string $feature): void
    {
        if (null !== $consent) {
            $this->choices->choose(new ToolChoice('anne', WebResearch::TOOL, $consent, new \DateTimeImmutable()));
        }

        $this->features->choose(new FeatureChoice('anne', Feature::WebSearch, false, $this->clock->now()));
        $this->settings = ['features' => ['web_search' => $feature]];
        $this->workStep([self::concluded()])->take(self::work());
        $this->dueTasks([new TextResult('Rien de neuf.')])->run();

        self::assertCount(2, $this->calls);

        foreach ($this->calls as $call) {
            self::assertContains('read_inbox', self::offered($call));
            self::assertNotContains(WebResearch::TOOL, self::offered($call));
            self::assertArrayNotHasKey('server_tools', $call['options']);
        }
    }

    /**
     * @return iterable<string, array{?ToolConsent, string}>
     */
    public static function closed(): iterable
    {
        yield 'interdite par la personne' => [ToolConsent::Forbidden, 'on'];
        yield 'sur demande : personne n\'est là pour répondre' => [ToolConsent::Ask, 'on'];
        yield 'coupée par les réglages' => [null, 'off'];
        yield 'coupée par la personne' => [null, 'choice'];
    }

    /**
     * @param list<ResultInterface> $script
     */
    private function workStep(array $script): WorkStep
    {
        $assistant = $this->assistant($script);

        return new WorkStep($assistant, $this->gateway, $this->ceilings, $this->store, $this->clock, new Timing());
    }

    /**
     * @param list<ResultInterface> $script
     */
    private function dueTasks(array $script): DueTasks
    {
        $assistant = $this->assistant($script);
        $conversations = new InMemoryConversations();
        $tasks = new InMemoryScheduledTasks();
        $tasks->add(new ScheduledTask('t1', 'anne', null, null, 'chat', 'Le tarif', 'Chercher le tarif du kWh.', null, new \DateTimeImmutable('2026-12-21 09:59:00'), ScheduledTaskState::Active, new \DateTimeImmutable('2026-12-20 18:00:00')));

        return new DueTasks($tasks, new InMemoryTaskPasses(), new TaskBook([], [], [], TestPurpose::class), $assistant, new Chat($assistant, $conversations, $this->clock, TestPurpose::class), $conversations, new InMemoryInitiatives(), $this->clock, new Timing(), TestPurpose::class);
    }

    private static function work(WorkRules $rules = new WorkRules()): Work
    {
        return new Work(TestPurpose::Chat, 'anne', 'Le tarif', 'Trouver le tarif du kWh pour le 12 rue des Lilas.', rules: $rules);
    }

    private static function concluded(): ToolCallResult
    {
        return new ToolCallResult([new ToolCall('fin', 'conclude', ['state' => 'done', 'text' => 'Trouvé.'])]);
    }

    /**
     * @param list<ResultInterface> $script
     */
    private function assistant(array $script): Assistant
    {
        $client = new MockModelClient(function ($model, $payload, array $options) use (&$script): ResultInterface {
            $this->calls[] = ['payload' => $payload, 'options' => $options];
            $result = array_shift($script);
            \assert($result instanceof ResultInterface);

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $this->store = $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize($this->settings + [
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
        ])));
        $log = new InMemoryCallLog();
        $features = new Features($store, $this->features);
        $names = new FixedPrivateNames(['Anne Martin']);
        $protections = new Protections($store);
        $this->ceilings = new Ceilings($log, $this->clock, $store);
        $this->gateway = $gateway = new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), $this->ceilings, $log, $this->clock, features: $features, privateNames: $names, protections: $protections);
        $scope = new RunScope();
        $tools = new Toolbox([new LookUpTool(), new ReadInboxTool(), ...($this->withSearch ? [new SearchWebTool(new WebResearch($gateway, $names, protections: $protections), TestPurpose::Research, $scope, protections: $protections)] : [])]);

        return new Assistant($gateway, new SearchWordingToolbox($tools, $protections), new PermissionToolAccess(), $store, $log, $scope, features: $features, choices: $this->choices, protections: $protections);
    }

    /**
     * @param array<string, string> $arguments
     */
    private static function calls(array $arguments): ToolCallResult
    {
        return new ToolCallResult([new ToolCall('call-search', WebResearch::TOOL, $arguments)]);
    }

    /**
     * @param array{payload: mixed, options: array<string, mixed>} $call
     *
     * @return list<string>
     */
    private static function offered(array $call): array
    {
        $names = [];

        foreach (\is_array($call['options']['tools'] ?? null) ? $call['options']['tools'] : [] as $tool) {
            $names[] = \is_array($tool) && \is_array($tool['function'] ?? null) && \is_string($tool['function']['name'] ?? null) ? $tool['function']['name'] : '';
        }

        return $names;
    }
}
