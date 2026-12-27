<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\Agent\WebResearch;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FixedPrivateNames;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\WebSource;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Une recherche sur internet ne reçoit que ses propres mots, et ne rend que ce que les pages
 * trouvées disent.
 */
final class WebResearchTest extends TestCase
{
    /** @var list<array{url: string, body: string}> */
    private array $sent = [];

    private InMemoryCallLog $log;

    protected function setUp(): void
    {
        $this->log = new InMemoryCallLog();
    }

    public function testAWebSearchReceivesOnlyItsOwnWordsAndRendersWhatTheFoundPagesSay(): void
    {
        $research = $this->research(self::claude('{"summary": "L\'option heures creuses coûte 0,21 € le kWh en 2026.", "sources": ["https://tarifs.exemple.fr/hc/", "https://inventee.exemple.fr/"]}'));

        $finding = $research->find(TestPurpose::Research, 'Le prix du kWh en heures creuses', 'tarif kWh heures creuses 2026', new CallContext(account: 'anne', subject: 'note:12'));

        self::assertFalse($finding->isRefused());
        self::assertSame('L\'option heures creuses coûte 0,21 € le kWh en 2026.', $finding->summary);
        self::assertSame(['https://tarifs.exemple.fr/hc'], array_map(static fn (WebSource $source): string => $source->url, $finding->sources), 'une page citée que le moteur n\'a pas rendue ne reste pas');
        self::assertSame(['tarif kWh heures creuses 2026'], $finding->searches);
        self::assertSame('claude-haiku-4-5', $finding->model);
        self::assertSame([1200, 80], [$finding->inputTokens, $finding->outputTokens]);

        self::assertCount(1, $this->sent);
        $body = json_decode($this->sent[0]['body'], true);
        self::assertIsArray($body);
        self::assertSame(3, $body['tools'][0]['max_uses'] ?? null, 'les recherches sont bornées');
        $messages = (string) json_encode($body['messages'], \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Le prix du kWh en heures creuses', $messages);
        self::assertStringContainsString('tarif kWh heures creuses 2026', $messages);
        self::assertCount(1, $body['messages'], 'rien d\'autre que la question et la recherche');
        self::assertSame(['research'], array_map(static fn ($record): string => $record->purpose, $this->log->records()), 'l\'appel passe par la porte, sous l\'usage donné');
        self::assertSame('anne', $this->log->records()[0]->account);
    }

    public function testTheInstructionThePackageWritesForASearchIsNotJudgedAgainstThePrivateNamesButTheApplicationsMannerIs(): void
    {
        $answer = '{"summary": "0,21 € le kWh.", "sources": ["https://tarifs.exemple.fr/hc"]}';
        $finding = $this->research(self::claude($answer), new FixedPrivateNames(['Dans', 'Pages']), 'Tutoie la personne.')
            ->find(TestPurpose::Research, 'Le prix du kWh en heures creuses', 'tarif kWh heures creuses 2026');

        $body = json_decode($this->sent[0]['body'], true);
        self::assertIsArray($body);
        self::assertSame(3, $body['tools'][0]['max_uses'] ?? null, 'un nom privé qui est aussi un mot de la consigne du paquet ne retire pas la recherche');
        self::assertStringContainsString('Tutoie la personne.', (string) json_encode($body['system'] ?? null, \JSON_UNESCAPED_UNICODE), 'la phrase de ton de l\'application suit la consigne');
        self::assertSame('0,21 € le kWh.', $finding->summary);

        $this->sent = [];
        $this->research(self::claude($answer), new FixedPrivateNames(['Anne']), 'Tutoie Anne.')
            ->find(TestPurpose::Research, 'Le prix du kWh en heures creuses', 'tarif kWh heures creuses 2026');
        $body = json_decode($this->sent[0]['body'], true);
        self::assertIsArray($body);
        self::assertArrayNotHasKey('tools', $body, 'ce que l\'application ajoute à la consigne reste jugé');
    }

    public function testASearchWhoseWordsAreNotPublicIsRefusedWithItsReasonAndNothingLeaves(): void
    {
        $research = $this->research(self::claude('{"summary": null, "sources": []}'), new FixedPrivateNames(['Anne Martin']));

        foreach ([
            ['Cadeau pour Anne Martin', 'idée cadeau Martin Anne', 'La question'],
            ['Pharmacie de garde', 'pharmacie 12 rue des Lilas', 'La recherche'],
            ['Qui appelle', '06 12 34 56 78', 'La recherche'],
            ['Le code', 'mot de passe : Zx9!kLm2', 'La recherche'],
        ] as [$question, $query, $what]) {
            $finding = $research->find(TestPurpose::Research, $question, $query);

            self::assertTrue($finding->isRefused(), $query);
            self::assertStringStartsWith($what, (string) $finding->refusal);
            self::assertNull($finding->summary);
        }

        self::assertTrue($research->find(TestPurpose::Research, '', 'tarif')->isRefused());
        self::assertSame([], $this->sent, 'rien n\'est parti');
        self::assertSame([], $this->log->records());
    }

    public function testASummaryThatWouldMakeSomeoneCallOrWriteIsThrownAwayAndSoIsOneWithoutAnyFoundPage(): void
    {
        $contact = $this->research(self::claude('{"summary": "Appelez le 02 35 90 12 34 pour souscrire.", "sources": ["https://tarifs.exemple.fr/hc/"]}'))
            ->find(TestPurpose::Research, 'Le prix du kWh', 'tarif kWh');

        self::assertNull($contact->summary);
        self::assertFalse($contact->found());

        $unfounded = $this->research(self::claude('{"summary": "Environ vingt centimes.", "sources": []}', withSearch: false))
            ->find(TestPurpose::Research, 'Le prix du kWh', 'tarif kWh');

        self::assertNull($unfounded->summary, 'sans page rendue par le moteur, rien n\'est dit');
        self::assertSame([], $unfounded->searches);
    }

    public function testWithThePrivateSearchProtectionOffPrivateWordsLeaveButASecretAMailALinkOrAPhoneNeverDo(): void
    {
        $names = new FixedPrivateNames(['Anne Martin']);
        $answer = self::claude('{"summary": "Ouverte ce soir.", "sources": ["https://tarifs.exemple.fr/hc/"]}');
        $finding = $this->research($answer, $names, protections: ['private_search' => 'off'])
            ->find(TestPurpose::Research, 'La pharmacie la plus proche de chez Anne Martin', 'pharmacie de garde 12 rue des Lilas Dieppe 30/12/2026');

        self::assertSame('Ouverte ce soir.', $finding->summary);
        self::assertSame([], $names->asked, 'les noms privés ne se demandent même plus');
        $body = json_decode($this->sent[0]['body'], true);
        self::assertIsArray($body);
        self::assertSame(3, $body['tools'][0]['max_uses'] ?? null, 'la porte laisse l\'appel chercher');

        $this->sent = [];

        foreach (['mot de passe : Zx9!kLm2', 'anne.martin@exemple.fr', 'https://exemple.fr/page', '06 12 34 56 78'] as $query) {
            $refused = $this->research($answer, $names, protections: ['private_search' => 'off'])->find(TestPurpose::Research, 'La question', $query);

            self::assertSame(\sprintf(WebResearch::REFUSED_CONTACT, 'La recherche'), $refused->refusal, $query);
        }

        self::assertSame([], $this->sent, 'rien n\'est parti');
    }

    public function testASummaryKeepsAContactOnlyWhenTheContactsProtectionIsOff(): void
    {
        $summary = fn (array $protections): ?string => $this->research(self::claude('{"summary": "Appelez le 02 35 90 12 34.", "sources": ["https://tarifs.exemple.fr/hc/"]}'), protections: $protections)
            ->find(TestPurpose::Research, 'Le prix du kWh', 'tarif kWh')->summary;

        self::assertNull($summary([]));
        self::assertNull($summary(['contacts' => 'on', 'private_search' => 'off']));
        self::assertSame('Appelez le 02 35 90 12 34.', $summary(['contacts' => 'off']));
    }

    /**
     * @param array<string, string> $protections
     */
    private function research(JsonMockResponse $response, ?FixedPrivateNames $names = null, ?string $manner = null, array $protections = []): WebResearch
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($response): JsonMockResponse {
            $this->sent[] = ['url' => $url, 'body' => (string) ($options['body'] ?? '')];

            return $response;
        });
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 5.0, 'search' => 0.01]];
        $store = new InMemorySettingsStore();
        $clock = new MockClock('2026-12-21 10:00:00');
        $store->add(new SettingsVersion('v1', $clock->now(), 'test', null, SettingsSchema::normalize([
            'currency' => 'USD',
            'zones' => ['default' => 'any'],
            'roles' => ['strong' => ['model' => 'claude']],
            'models' => ['claude' => ['model' => 'claude-haiku-4-5', 'platform' => 'anthropic', 'family' => 'claude', 'prices' => $price]],
            'protections' => $protections,
        ])));
        $gateway = new Gateway(
            $store,
            new ServiceLocator(['anthropic' => static fn (): PlatformInterface => AnthropicFactory::createPlatform('clé-test', $http)]),
            new Ceilings($this->log, $clock),
            $this->log,
            $clock,
            new NullLogger(),
            privateNames: $names,
            protections: new Protections($store),
        );

        return new WebResearch($gateway, $names, $manner, protections: new Protections($store));
    }

    private static function claude(string $answer, bool $withSearch = true): JsonMockResponse
    {
        $search = $withSearch ? [
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'tarif kWh heures creuses 2026']],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [
                ['type' => 'web_search_result', 'url' => 'https://tarifs.exemple.fr/hc', 'title' => 'Tarifs heures creuses', 'encrypted_content' => 'x'],
            ]],
        ] : [];

        return new JsonMockResponse([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-4-5',
            'content' => [...$search, ['type' => 'text', 'text' => $answer]],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1200, 'output_tokens' => 80, 'server_tool_use' => ['web_search_requests' => $withSearch ? 1 : 0]],
        ]);
    }
}
