<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminController;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CallTrace;
use ArnaudMoncondhuy\Synapse\CallTraces;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureMode;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\McpCall;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

final class AdminPagesTest extends TestCase
{
    private SynapseTestKernel $kernel;

    private KernelBrowser $browser;

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testThePagesStayClosedUntilTheApplicationGrantsTheRoleItNamed(): void
    {
        $this->boot([]);

        foreach (['/ia/', '/ia/appels', '/ia/appels/'.Uuid::v7()->toRfc4122(), '/ia/depenses', '/ia/outils', '/ia/reglages', '/ia/reglages/versions'] as $page) {
            $this->browser->request('GET', $page);
            self::assertSame(403, $this->statusCode(), $page.' demande ROLE_ADMIN, que personne n\'a ici');
        }
    }

    public function testTheOverviewShowsTheModelOfEachPurposeAndWhatTheDayHasCost(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Answered, 250_000);
        $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: 'quota');

        $this->browser->request('GET', '/ia/');

        self::assertSame(200, $this->statusCode());
        $content = $this->content();
        self::assertStringContainsString('0,25 USD', $content, 'la dépense du jour');
        self::assertStringContainsString('du plafond de 1,50 USD', $content);
        self::assertStringContainsString('scripted-strong', $content, 'le modèle de l\'usage qui demande le rôle fort');
        self::assertStringContainsString('aria-valuenow="17"', $content, 'la part du plafond déjà dépensée');
    }

    public function testTheCallLogFiltersByPurposeAndOutcomeAndShowsEveryCallOfTheSameAnswer(): void
    {
        $this->boot();
        $first = $this->record('chat', 'scripted-light', Outcome::Answered, 1000, run: 'reponse-1');
        $this->record('chat', 'scripted-light', Outcome::Answered, 2000, run: 'reponse-1');
        $this->record('sorting', 'scripted-light', Outcome::Failed, 0, error: 'quota');

        self::assertSame(1, $this->log()->count(new CallQuery(purpose: 'sorting')));
        self::assertSame(2, $this->log()->count(new CallQuery(outcome: Outcome::Answered)));
        self::assertSame($first->id, $this->log()->get($first->id)?->id);

        $this->browser->request('GET', '/ia/appels', ['issue' => 'failed']);
        self::assertStringContainsString('1 appel', $this->content());
        self::assertStringContainsString('quota', $this->content());

        $this->browser->request('GET', '/ia/appels/'.$first->id);
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('Les 2 appels de la même réponse', $this->content());
        self::assertStringContainsString('0,0030 USD en tout', $this->content());

        $this->browser->request('GET', '/ia/appels/'.Uuid::v7()->toRfc4122());
        self::assertSame(404, $this->statusCode());
    }

    public function testSettingsChangedOnScreenServeFromTheNextCallAsANewVersionThatSaysWhoSavedIt(): void
    {
        $this->boot();
        $before = \count($this->store()->history());

        $this->browser->request('POST', '/ia/reglages', [
            '_token' => $this->token(),
            'roles' => ['standard' => ['model' => 'scripted-strong', 'thinking' => 'low']],
            'purposes' => ['chat' => ['model' => '', 'thinking' => '']],
            'daily' => '2,5',
            'answer' => '',
            'note' => 'Un modèle plus fort pour la discussion',
        ]);

        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages?enregistre=1'));
        $current = $this->store()->current();
        self::assertCount($before + 1, $this->store()->history());
        self::assertSame(AdminController::ANONYMOUS, $current?->author);
        self::assertSame('Un modèle plus fort pour la discussion', $current->note);
        self::assertSame('scripted-strong', $current->settings()->route(Role::Standard)?->name);
        self::assertSame(2_500_000, $current->settings()->daily?->micros);
    }

    public function testTheAdminGivesEachFeatureOneOfThreeSettingsOnTheSettingsPage(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages');
        $options = $this->browser->getCrawler()->filter('select[name="features[web_search]"] option');

        self::assertSame(['Désactivée', 'Toujours activée', 'Au choix de chaque personne'], $options->each(static fn ($option): string => trim($option->text())));
        self::assertSame('on', $this->browser->getCrawler()->filter('select[name="features[web_search]"] option[selected]')->attr('value'), 'sans réglage, toujours activée');

        $this->browser->request('POST', '/ia/reglages', [
            '_token' => $this->token(),
            'features' => ['web_search' => 'choice', 'openings' => 'off', 'inconnue' => 'off'],
        ]);

        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages?enregistre=1'));
        $settings = $this->store()->current()?->settings();
        self::assertSame(FeatureMode::Choice, $settings?->featureMode(Feature::WebSearch));
        self::assertSame(FeatureMode::Off, $settings->featureMode(Feature::Openings));

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'features' => ['web_search' => 'parfois']]);
        self::assertSame(422, $this->browser->getResponse()->getStatusCode(), 'une valeur hors des trois est refusée');
    }

    public function testSettingsThatWouldLeaveACallWithoutAModelAreRefusedOnScreenAndNothingIsSaved(): void
    {
        $this->boot();
        $before = \count($this->store()->history());

        $this->browser->request('POST', '/ia/reglages/document', ['_token' => $this->token(), 'document' => '{"roles": {"standard": {"model": "inconnu"}}, "models": {}}']);
        self::assertSame(422, $this->statusCode());
        self::assertStringContainsString('Ces réglages ne sont pas enregistrés', $this->content());

        $this->browser->request('POST', '/ia/reglages/document', ['_token' => $this->token(), 'document' => '{"roles":']);
        self::assertSame(422, $this->statusCode());
        self::assertStringContainsString('n&#039;est pas un JSON lisible', $this->content());

        self::assertCount($before, $this->store()->history());
    }

    public function testGoingBackToAPastVersionSavesItAgainWithoutErasingAnything(): void
    {
        $this->boot();
        $first = $this->store()->current();
        self::assertNotNull($first);
        $this->editor()->save(['ceilings' => ['daily' => 9.0]] + SynapseTestKernel::settings(), 'compte-7');

        $this->browser->request('POST', '/ia/reglages/versions/'.$first->id, ['_token' => $this->token()]);

        self::assertTrue($this->browser->getResponse()->isRedirect());
        self::assertCount(3, $this->store()->history());
        self::assertSame(1_500_000, $this->store()->current()?->settings()->daily?->micros);
        self::assertStringStartsWith('Retour aux réglages du ', (string) $this->store()->current()->note);
    }

    public function testEverythingThatWritesOnTheseScreensAsksForTheFormToken(): void
    {
        $this->boot();
        $before = \count($this->store()->history());

        foreach (['/ia/reglages', '/ia/reglages/document', '/ia/reglages/essai'] as $page) {
            $this->browser->request('POST', $page, ['_token' => 'faux', 'daily' => '3', 'document' => '{}']);
            self::assertSame(403, $this->statusCode(), $page);
        }

        self::assertCount($before, $this->store()->history());
    }

    public function testTheTraceOfACallShowsWhatTheModelReadAndWhatItAnswered(): void
    {
        $this->boot();
        $this->gateway()->ask(TestPurpose::Chat, new MessageBag(Message::forSystem('Tu ranges des fiches.'), Message::ofUser('Où est la fiche 12 ?')));
        $call = $this->log()->search(new CallQuery(), 1, 0)[0];

        $this->browser->request('GET', '/ia/appels/'.$call->id, ['vue' => 'messages']);
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('Où est la fiche 12 ?', $this->content());

        $this->browser->request('GET', '/ia/appels/'.$call->id, ['vue' => 'consigne']);
        self::assertStringContainsString('Tu ranges des fiches.', $this->content());
    }

    public function testTheCallsCanBeListedByAnswerWithTheirCallsAddedUp(): void
    {
        $this->boot();
        $this->record('chat', 'claude-test', Outcome::Failed, 1000, 'timeout', 'run-a');
        $this->record('chat', 'claude-test', Outcome::Answered, 2000, null, 'run-a');
        $this->record('chat', 'claude-test', Outcome::Answered, 500, null, 'run-b');
        $this->record('chat', 'claude-test', Outcome::Answered, 500);

        $this->browser->request('GET', '/ia/appels', ['vue' => 'reponses']);

        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('2 réponses', $this->content(), 'un appel hors réponse ne compte pas');
        $rows = $this->browser->getCrawler()->filter('tbody tr')->each(static fn ($row): array => $row->filter('td')->each(static fn ($cell): string => trim($cell->text())));
        $byCalls = array_column($rows, null, 2);
        self::assertArrayHasKey('2 appels', $byCalls);
        self::assertSame('1 échec en route', $byCalls['2 appels'][5]);
        self::assertArrayHasKey('1 appel', $byCalls);
    }

    public function testACallSaysWhichVersionOfTheSettingsServedIt(): void
    {
        $this->boot();
        $this->gateway()->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Avant.')));
        $before = $this->log()->search(new CallQuery(), 1, 0)[0];
        sleep(1);
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-9', 'modèle plus rapide');
        $this->gateway()->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Après.')));
        $after = $this->log()->search(new CallQuery(), 1, 0)[0];

        $this->browser->request('GET', '/ia/appels/'.$before->id);
        $served = $this->browser->getCrawler()->filter('dt')->reduce(static fn ($term): bool => 'Réglages' === $term->text())->nextAll()->first()->text();
        self::assertStringContainsString('compte-7', $served);
        self::assertStringNotContainsString('en service aujourd\'hui', $served, 'l\'appel d\'avant a servi l\'ancienne version');

        $this->browser->request('GET', '/ia/appels/'.$after->id);
        $served = $this->browser->getCrawler()->filter('dt')->reduce(static fn ($term): bool => 'Réglages' === $term->text())->nextAll()->first()->text();
        self::assertStringContainsString('compte-9 · « modèle plus rapide » · en service aujourd\'hui', $served);
    }

    public function testErasingTheTracesKeepsTheCallLogAndAsksForTheFormToken(): void
    {
        $this->boot();
        $this->gateway()->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Où est la fiche 12 ?')));
        $call = $this->log()->search(new CallQuery(), 1, 0)[0];

        $this->browser->request('POST', '/ia/appels/traces/effacer', ['_token' => 'faux']);
        self::assertNotNull($this->service('test.call_traces', CallTraces::class)->get($call->id), 'sans le bon jeton, rien ne s\'efface');

        $this->browser->request('POST', '/ia/appels/traces/effacer', ['_token' => $this->token()]);
        self::assertSame(303, $this->statusCode());
        $this->browser->followRedirect();

        self::assertStringContainsString('Une trace effacée : le journal des appels reste.', $this->content());
        self::assertNull($this->service('test.call_traces', CallTraces::class)->get($call->id));
        self::assertCount(1, $this->log()->search(new CallQuery(), 10, 0), 'le journal garde l\'appel');
    }

    public function testATraceShowsWhatEachToolReturnedForThisCallAndNotAnEarlierOneOfTheSameName(): void
    {
        $this->boot();
        $asking = $this->record('chat', 'scripted-light', Outcome::Answered, 1000, run: 'reponse-2');
        $answering = $this->record('chat', 'scripted-light', Outcome::Answered, 1000, run: 'reponse-2');
        $traces = $this->service('test.call_traces', CallTraces::class);
        $traces->record(new CallTrace($asking->id, new \DateTimeImmutable(), null, [], [], null, [['name' => 'look_up', 'arguments' => '{"name": "Basile"}']], 'tool_use', null, null));
        $traces->record(new CallTrace($answering->id, new \DateTimeImmutable(), null, [
            ['role' => 'user', 'text' => 'Et Anne ?', 'files' => 0, 'tool' => null],
            ['role' => 'tool', 'text' => 'Fiche de Anne', 'files' => 0, 'tool' => 'look_up'],
            ['role' => 'assistant', 'text' => 'Anne est là.', 'files' => 0, 'tool' => null],
            ['role' => 'user', 'text' => 'Et Basile ?', 'files' => 0, 'tool' => null],
            ['role' => 'tool', 'text' => 'Fiche de Basile', 'files' => 0, 'tool' => 'look_up'],
        ], [], 'Basile est là.', [], 'end_turn', null, null));

        $this->browser->request('GET', '/ia/appels/'.$asking->id, ['vue' => 'outils']);

        self::assertStringContainsString('Fiche de Basile', $this->content());
        self::assertStringNotContainsString('Fiche de Anne', $this->content());
    }

    public function testTracesAreWrittenInDevelopmentAndStayOffInProductionUnlessTheApplicationSwitchesThemOn(): void
    {
        $this->boot(traces: ['enabled' => false]);
        $this->gateway()->ask(TestPurpose::Chat, 'Bonjour');
        $call = $this->log()->search(new CallQuery(), 1, 0)[0];

        self::assertNull($this->service('test.call_traces', CallTraces::class)->get($call->id));
        $this->browser->request('GET', '/ia/appels/'.$call->id);
        self::assertStringContainsString('l\'application ne les a pas allumées', $this->content());
        $this->kernel->shutdown();

        $this->boot();
        $this->gateway()->ask(TestPurpose::Chat, 'Bonjour');
        self::assertNotNull($this->service('test.call_traces', CallTraces::class)->get($this->log()->search(new CallQuery(), 1, 0)[0]->id), 'en développement, les traces s\'écrivent sans rien demander');
        $this->kernel->shutdown();

        $this->boot(debug: false);
        $this->gateway()->ask(TestPurpose::Chat, 'Bonjour');
        self::assertNull($this->service('test.call_traces', CallTraces::class)->get($this->log()->search(new CallQuery(), 1, 0)[0]->id), 'en production, elles restent coupées tant que l\'application ne les allume pas');
    }

    public function testSpendingIsBrokenDownByModelPartOfTheApplicationPurposeAccountAndReason(): void
    {
        $this->boot();
        $this->record('learning.atelier', 'scripted-light', Outcome::Answered, 3000);
        $this->record('learning.reponse', 'scripted-light', Outcome::Answered, 1000);
        $this->record('chat', 'scripted-strong', Outcome::Failed, 0, error: 'quota');

        $this->browser->request('GET', '/ia/depenses', ['periode' => '7']);

        self::assertSame(200, $this->statusCode());
        $content = $this->content();
        self::assertStringContainsString('value="7" checked', $content, 'la période choisie reste cochée');
        foreach (['Par modèle', 'Par partie de l&#039;application', 'Par usage', 'Un seul compte sur la période : anne', 'Pourquoi des appels n\'ont pas eu de réponse', 'learning · atelier', 'quota'] as $expected) {
            self::assertStringContainsString($expected, $content);
        }
    }

    public function testSpendingWithAnEmptyBreakdownStillShowsInsteadOfFailing(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Answered, 1000);

        $this->browser->request('GET', '/ia/depenses');

        self::assertSame(200, $this->statusCode(), 'aucun appel en échec : la rubrique des raisons est vide, la page s\'affiche quand même');
        self::assertStringNotContainsString('Pourquoi des appels', $this->content(), 'sans échec, la rubrique des raisons ne s\'affiche pas');
    }

    public function testSpendingSaysWhatShareOfTheTokensSentTheProviderCacheServedBackAndSaysNothingWithoutCache(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Answered, 1000);
        $this->browser->request('GET', '/ia/depenses');
        self::assertStringNotContainsString('relu dans le cache', $this->content(), 'sans rien de relu, la page ne parle pas du cache');

        $this->log()->record(new CallRecord(Uuid::v7()->toRfc4122(), 'chat', Role::Standard, 'scripted-light', 'global', new \DateTimeImmutable(), 800, Outcome::Answered, 100, 300, 0, 20, 0, 0, 500, Currency::Usd, 500, Currency::Usd, null, 'anne', null, null));
        $this->browser->request('GET', '/ia/depenses');

        self::assertStringContainsString('dont 60 % de l\'envoi relu dans le cache, à prix réduit', $this->content(), '300 tokens relus sur 500 envoyés en tout');
    }

    public function testDatesThatCannotBeReadSayWhichPeriodThePageShowsInstead(): void
    {
        $this->boot();

        $this->browser->request('GET', '/ia/depenses', ['periode' => 'dates', 'du' => '2026-12-20', 'au' => '2026-12-01']);
        self::assertStringContainsString('La première date vient après la seconde : la page montre les 30 derniers jours.', $this->content());

        $this->browser->request('GET', '/ia/depenses', ['periode' => 'dates', 'du' => '2026-12-01']);
        self::assertStringContainsString('Il faut les deux dates', $this->content());

        $this->browser->request('GET', '/ia/depenses', ['periode' => 'dates', 'du' => '2026-12-01', 'au' => '2026-12-03']);
        self::assertStringNotContainsString('la page montre les 30 derniers jours', $this->content());
        self::assertStringContainsString('du 01/12/2026 au 03/12/2026', $this->content(), 'deux dates lisibles font la période');
    }

    public function testTheLastTwentyFourHoursReadHourByHourOverExactlyTwentyFourHours(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Answered, 1000);

        $this->browser->request('GET', '/ia/depenses', ['periode' => '24h']);

        self::assertSame(200, $this->statusCode(), strip_tags($this->content()));
        self::assertStringContainsString('Heure par heure', $this->content());
        self::assertCount(24, $this->browser->getCrawler()->filter('.app-chart-bar'));
    }

    public function testThePagesOpenWhenTheAssistantMayDelegateToHelpers(): void
    {
        $this->boot(synapse: ['common_tools' => ['ask_person', 'delegate']]);

        foreach (['/ia/', '/ia/depenses', '/ia/outils'] as $page) {
            $this->browser->request('GET', $page);
            self::assertSame(200, $this->statusCode(), $page.' s\'ouvre quand les aides enveloppent les outils');
        }
    }

    public function testTheToolsPageShowsWhatTheModelReadsAndOnlyTheEffectEachToolDeclares(): void
    {
        $this->boot();

        $this->browser->request('GET', '/ia/outils');

        self::assertSame(200, $this->statusCode());
        $content = $this->content();
        self::assertStringContainsString('look_up', $content);
        self::assertStringContainsString('Cherche une fiche par son nom.', $content);
        self::assertStringContainsString('Il peut détruire, et aucun droit ne le garde.', $content);
        self::assertStringContainsString('Sa description est trop maigre', $content);
        self::assertStringContainsString('effet inconnu', $content, 'un outil qui ne dit rien de son effet n\'est pas présenté comme destructeur');
        self::assertStringContainsString('demande confirmation', $content);
        $summaries = $this->browser->getCrawler()->filter('details summary')->each(static fn ($summary): string => $summary->text());
        $reviewed = array_map(static fn (string $summary): bool => str_contains($summary, 'à revoir'), $summaries);
        $first = $reviewed;
        rsort($first);
        self::assertContains(true, $reviewed);
        self::assertSame($first, $reviewed, 'les outils à revoir passent en tête');
    }

    public function testTheToolsPageShowsWhereEachToolIsOfferedWhenTheApplicationPlacesThem(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/outils');
        self::assertStringNotContainsString('Où chaque outil est proposé', $this->content(), 'sans placement, pas de tableau');

        $this->kernel->shutdown();
        $this->boot(synapse: ['tool_places' => ['look_up' => ['assistant', 'mcp'], 'delete_note' => ['assistant']]]);
        $this->browser->request('GET', '/ia/outils');

        $table = $this->browser->getCrawler()->filter('table')->reduce(static fn ($table): bool => str_contains($table->text(), 'serveur MCP'));
        self::assertCount(1, $table);
        self::assertSame(['Outil', 'assistant', 'serveur MCP'], $table->filter('thead th')->each(static fn ($cell): string => trim($cell->text())));
        self::assertSame([['delete_note', 'proposé', '—'], ['look_up', 'proposé', 'proposé']], $table->filter('tbody tr')->each(static fn ($row): array => $row->filter('td')->each(static fn ($cell): string => trim($cell->text()))));
    }

    public function testTheToolsPageListsTheLatestMcpCallsAndTheirOutcome(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/outils');
        self::assertStringNotContainsString('Appels reçus par le serveur MCP', $this->content(), 'sans appel, pas de cadre vide');

        $this->service('test.mcp_calls', McpCalls::class)->add(new McpCall('01a2889f-6a6f-7838-935d-722c4c55f800', new \DateTimeImmutable('2026-12-18 09:30'), 'look_up', 'claire@example.test', ['name'], 42, McpCall::REFUSED));
        $this->browser->request('GET', '/ia/outils');

        $row = $this->browser->getCrawler()->filter('table')->last()->filter('tbody tr');
        self::assertCount(1, $row);
        self::assertStringContainsString('Appels reçus par le serveur MCP', $this->content());
        self::assertSame(['18/12/2026 09:30', 'look_up', 'claire@example.test', 'name', '42 ms', 'refusé : droit manquant'], $row->filter('td')->each(static fn ($cell): string => trim($cell->text())));
    }

    /**
     * @param array<string, mixed>|null $admin   la configuration des pages ; nulle, elles sont ouvertes
     * @param array<string, mixed>      $traces  la configuration des traces
     * @param bool                      $debug   le mode développement
     * @param array<string, mixed>      $synapse le reste de la configuration du paquet
     */
    private function boot(?array $admin = null, array $traces = [], bool $debug = true, array $synapse = []): void
    {
        $this->kernel = new SynapseTestKernel(['admin' => $admin ?? ['role' => null], 'traces' => $traces] + $synapse, withChat: true, debug: $debug);
        $this->kernel->boot();

        $manager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-7');
        $this->browser = $this->service('test.client', KernelBrowser::class);
        $this->browser->disableReboot();
    }

    private function record(string $purpose, string $model, Outcome $outcome, int $micros, ?string $error = null, ?string $run = null): CallRecord
    {
        $record = new CallRecord(Uuid::v7()->toRfc4122(), $purpose, Role::Standard, $model, 'global', new \DateTimeImmutable(), 800, $outcome, 100, 0, 0, 20, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, $error, 'anne', null, $run);
        $this->log()->record($record);

        return $record;
    }

    private function token(): string
    {
        $this->browser->request('GET', '/ia/reglages');

        return (string) $this->browser->getCrawler()->filter('input[name="_token"]')->first()->attr('value');
    }

    private function statusCode(): int
    {
        return $this->browser->getInternalResponse()->getStatusCode();
    }

    private function content(): string
    {
        return $this->browser->getInternalResponse()->getContent();
    }

    private function log(): CallLog
    {
        return $this->service('test.call_log', CallLog::class);
    }

    private function gateway(): Gateway
    {
        return $this->service('test.gateway', Gateway::class);
    }

    private function store(): SettingsStore
    {
        return $this->service('test.settings_store', SettingsStore::class);
    }

    private function editor(): SettingsEditor
    {
        return $this->service('test.editor', SettingsEditor::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $id, string $class): object
    {
        $service = $this->kernel->getContainer()->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
