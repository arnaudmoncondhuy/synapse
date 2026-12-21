<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\WebResearch;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFeatureChoices;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FixedPrivateNames;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\Tool\SearchWebTool;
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

    public function testAnAnswerThatMayNotSearchIsNotOfferedTheSearchTool(): void
    {
        $assistant = $this->assistant([new TextResult('Bonjour.')]);

        $assistant->answer(TestPurpose::Chat, new MessageBag(Message::ofUser('Bonjour')));

        self::assertNotContains(WebResearch::TOOL, self::offered($this->calls[0]));
        self::assertContains('look_up', self::offered($this->calls[0]));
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
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
        ])));
        $log = new InMemoryCallLog();
        $clock = new MockClock('2026-12-21 10:00:00');
        $features = new Features($store, new InMemoryFeatureChoices());
        $names = new FixedPrivateNames(['Anne Martin']);
        $gateway = new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $clock), $log, $clock, features: $features, privateNames: $names);
        $scope = new RunScope();
        $tools = new Toolbox([new LookUpTool(), new SearchWebTool(new WebResearch($gateway, $names), TestPurpose::Research, $scope)]);

        return new Assistant($gateway, $tools, new PermissionToolAccess(), $store, $log, $scope, features: $features);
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
