<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Bridge\Console\PurgeTracesCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminScreen;
use ArnaudMoncondhuy\Synapse\Bridge\Web\MapScreen;
use ArnaudMoncondhuy\Synapse\BriefPiece;
use ArnaudMoncondhuy\Synapse\BriefReading;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CallTrace;
use ArnaudMoncondhuy\Synapse\CallTraces;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureMode;
use ArnaudMoncondhuy\Synapse\Gateway\BriefReader;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\McpCall;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\ModelProbe;
use ArnaudMoncondhuy\Synapse\ModelRests;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Prompt;
use ArnaudMoncondhuy\Synapse\Prompts;
use ArnaudMoncondhuy\Synapse\PromptStore;
use ArnaudMoncondhuy\Synapse\PromptVersion;
use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use ArnaudMoncondhuy\Synapse\QuotaRetry;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\TaskList;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\AbleTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\DownMcpToolbox;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\EmbeddingPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\EmbeddingTestTasks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FarModelProbe;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\LabelledTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\OwnMcpToolbox;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\OwnTriggerCaseTestTasks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\OwnTriggerTestTasks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ScriptedPlatform;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\SharedPurposeTestTasks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\StagedTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\StagedTestTasks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPrompts;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\WakeBeforeAnswerTestTasks;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

final class AdminPagesTest extends TestCase
{
    /** Le passage de 0 h 05 est celui du jour même pendant les cinq premières minutes de la journée. */
    private const string NEXT_NIGHT = '/prochain passage (aujourd\'hui|demain) à 0 h 05/';

    private SynapseTestKernel $kernel;

    private KernelBrowser $browser;

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testThePagesStayClosedUntilTheApplicationGrantsTheRoleItNamed(): void
    {
        $this->boot([]);

        foreach (['/ia/', '/ia/appels', '/ia/appels/'.Uuid::v7()->toRfc4122(), '/ia/depenses', '/ia/outils', '/ia/taches', '/ia/carte', '/ia/reglages', '/ia/reglages/versions'] as $page) {
            $this->browser->request('GET', $page);
            self::assertSame(403, $this->statusCode(), $page.' demande ROLE_ADMIN, que personne n\'a ici');
        }
    }

    public function testTheTabsFormTwoGroupsWhatIsReadThenWhatIsSetAndThoseOfTheApplicationComeInTheirOwn(): void
    {
        $this->boot(['role' => null, 'tabs' => [['label' => 'Consignes', 'route' => 'app_prompts']]]);
        $groups = [];

        foreach (['/ia/' => 'Suivi de l\'IA', '/ia/taches' => 'Suivi de l\'IA', '/ia/carte' => 'Suivi de l\'IA', '/ia/depenses' => 'Suivi de l\'IA', '/ia/appels' => 'Suivi de l\'IA', '/ia/reglages' => 'Réglages de l\'IA', '/ia/reglages/catalogue' => 'Réglages de l\'IA', '/ia/reglages/fonctions' => 'Réglages de l\'IA', '/ia/reglages/limites' => 'Réglages de l\'IA'] as $page => $title) {
            $this->browser->request('GET', $page);
            $crawler = $this->browser->getCrawler();

            self::assertSame($title, trim($crawler->filter('h1')->text()), $page);
            self::assertCount(1, $crawler->filter('.synapse-tabs [aria-current="page"]'), $page.' marque un seul onglet');
            $groups = $crawler->filter('.synapse-tabs [data-group]')->each(static fn ($group): array => [trim($group->filter('.synapse-tabs-label')->text()), ...$group->filter('a')->each(static fn ($tab): string => trim($tab->text()))]);
        }

        self::assertSame([
            ['Suivi', 'Aperçu', 'Tâches', 'Dépenses', 'Appels'],
            ['Réglages', 'Modèles', 'Outils et options', 'Limites'],
            ['L\'application', 'Consignes'],
        ], $groups);
    }

    public function testTheOverviewSaysWhatTheDayHasCostAndLeavesEachTaskToTheirOwnTab(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Answered, 250_000);
        $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: 'quota');

        $this->browser->request('GET', '/ia/');

        self::assertSame(200, $this->statusCode());
        $content = $this->content();
        self::assertStringContainsString('0,25 USD', $content, 'la dépense du jour');
        self::assertStringContainsString('de la limite de 1,50 USD', $content);
        self::assertStringContainsString('aria-valuenow="17"', $content, 'la part du plafond déjà dépensée');
        self::assertCount(0, $this->browser->getCrawler()->filter('table'), 'le détail de chaque tâche n\'a qu\'une place, l\'onglet « Tâches »');
        self::assertStringNotContainsString('scripted-strong', $content);

        $this->browser->request('GET', '/ia/taches');
        self::assertStringContainsString('scripted-strong', $this->browser->getCrawler()->filter('[data-task="research"]')->text(), 'le modèle de l\'usage qui demande le rôle fort');
    }

    public function testATaskNamesTheRealModelAndItsVersionNotOnlyItsSettingsName(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/taches');
        $content = $this->browser->getCrawler()->filter('[data-task="research"] [data-slot="set-model"]')->text();

        self::assertStringContainsString('scripted-strong-5-5', $content, 'le vrai nom et la version du modèle');
        self::assertStringContainsString('« scripted-strong » dans les réglages', $content, 'le nom des réglages en complément');

        $this->browser->request('GET', '/ia/reglages');

        self::assertStringContainsString('scripted-strong-5-5 (scripted-strong)', $this->content(), 'les listes de choix portent le vrai nom d\'abord, celui des réglages ensuite');

        $this->browser->request('GET', '/ia/reglages/catalogue');

        self::assertStringContainsString('scripted-strong-5-5', $this->content(), 'le catalogue montre le vrai nom');
    }

    public function testTheTrialOfTheModelsIsAskedToTheServiceTheApplicationGives(): void
    {
        $this->boot(services: [ModelProbe::class => FarModelProbe::class]);

        $this->browser->request('POST', '/ia/reglages/essai', ['_token' => $this->token()]);

        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('a répondu', $this->content());
        self::assertStringContainsString('la clé manque là-bas', $this->content());
        self::assertSame([], $this->log()->search(new CallQuery(), 5), 'aucun appel ne part d\'ici');
    }

    public function testTheOverviewFlagsAtTheTopAnActivityWhereAtLeastOneCallInFiveFailedThisWeek(): void
    {
        $this->boot();

        foreach (range(1, 6) as $each) {
            $this->record('chat', 'scripted-light', Outcome::Answered, 1_000);
            $this->record('sorting', 'scripted-light', Outcome::Answered, 1_000);
        }

        foreach (range(1, 3) as $each) {
            $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: 'UnsupportedCapability');
        }

        $this->record('sorting', 'scripted-light', Outcome::Failed, 0, error: 'quota');

        $this->browser->request('GET', '/ia/');
        $alert = $this->browser->getCrawler()->filter('.app-alert[data-tone="danger"]');

        self::assertCount(1, $alert, 'une seule alerte de panne en tête');
        self::assertStringContainsString('chat ne marche plus : 3 appels sur 9 n\'ont pas abouti ces sept jours', $alert->text());
        self::assertStringNotContainsString('sorting', $alert->text(), 'un échec isolé ne fait pas une panne');

        $this->browser->request('GET', '/ia/taches');
        self::assertSame('3 échecs', trim($this->browser->getCrawler()->filter('[data-task="chat"] > summary [data-slot="failed"]')->text()));
        self::assertSame('1 échec', trim($this->browser->getCrawler()->filter('[data-task="sorting"] > summary [data-slot="failed"]')->text()));
    }

    public function testATaskWhoseCallsWereServedAfterWaitingForAQuotaIsNotSaidToBeDown(): void
    {
        $this->boot();

        foreach (range(1, 3) as $demand) {
            $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: QuotaRetry::RETRIED);
            $this->record('chat', 'scripted-light', Outcome::Answered, 1_000);
        }

        $this->browser->request('GET', '/ia/');

        self::assertSame(200, $this->statusCode());
        self::assertStringNotContainsString('ne marche plus', $this->content());
    }

    public function testGoingBackToAVersionShowsWhatWouldChangeAndAsksForConfirmationFirst(): void
    {
        $this->boot();
        $first = $this->store()->current();
        self::assertNotNull($first);
        $this->editor()->save(['ceilings' => ['daily' => 9.0] + SynapseTestKernel::settings()['ceilings']] + SynapseTestKernel::settings(), 'compte-7');

        $this->browser->request('GET', '/ia/reglages/versions/'.$first->id);
        $crawler = $this->browser->getCrawler();
        $row = $crawler->filter('table tbody tr')->reduce(static fn ($tr): bool => str_contains($tr->text(), 'ceilings › daily'));

        self::assertCount(1, $row, 'la limite du jour fait partie de ce qui changerait');
        self::assertStringContainsString('9,0', $row->text(), 'la valeur en vigueur');
        self::assertStringContainsString('1,5', $row->text(), 'la valeur de cette version');
        self::assertSame('confirm', $crawler->filter('form[action$="'.$first->id.'"]')->attr('data-controller'), 'le retour demande confirmation');
    }

    public function testEachToolIsShownByItsReadableNameWithItsTechnicalNameBeside(): void
    {
        $this->boot();

        $this->browser->request('GET', '/ia/outils');
        $line = $this->browser->getCrawler()->filter('[data-tool="look_up"]');

        self::assertCount(1, $line);
        self::assertSame('Look up', $line->filter('strong')->text(), 'sans nom donné, le nom technique rendu lisible passe devant');
        self::assertSame('look_up', $line->filter('h3 code')->text(), 'le nom technique se lit dans son détail');
    }

    public function testAPurposeTheApplicationNamesIsShownByItsNameWithItsValueBesideAndAnUndeclaredOneAsBefore(): void
    {
        $this->boot(synapse: ['purposes' => LabelledTestPurpose::class]);
        $call = $this->record('chat', 'scripted-light', Outcome::Answered, 1000);
        $this->record('ancienne.lecture', 'scripted-light', Outcome::Answered, 1000);

        $this->browser->request('GET', '/ia/taches');
        $row = $this->browser->getCrawler()->filter('[data-task="chat"]');
        self::assertSame('Répondre dans la discussion', trim($row->filter('summary [data-slot="title"]')->text()), 'la liste des tâches nomme l\'activité');
        self::assertSame('chat', $row->filter('[data-slot="code"] code')->first()->text(), 'la valeur reste au bas de sa fiche, en gris');
        $former = $this->browser->getCrawler()->filter('[data-task="ancienne.lecture"] > summary');
        self::assertSame('ancienne · lecture', trim($former->filter('[data-slot="title"]')->text()), 'une activité que l\'application ne déclare plus garde sa valeur');
        self::assertStringContainsString('une tâche que l\'application ne déclare plus', $former->text());

        $this->browser->request('GET', '/ia/appels');
        self::assertSame('Trier une note', $this->browser->getCrawler()->filter('#synapse-calls-purpose option[value="sorting"]')->text(), 'le choix de l\'activité la nomme');
        self::assertCount(1, $this->browser->getCrawler()->filter('span[title="chat"]:contains("Répondre dans la discussion")'), 'une ligne du journal la nomme, la valeur en infobulle');

        $this->browser->request('GET', '/ia/appels/'.$call->id);
        self::assertStringContainsString('Répondre dans la discussion <code class="app-muted">chat</code>', $this->content());

        $this->browser->request('GET', '/ia/depenses', ['usage' => 'chat']);
        self::assertStringContainsString('Tâche : Répondre dans la discussion', $this->browser->getCrawler()->filter('.synapse-chip')->text());

        $this->browser->request('GET', '/ia/reglages');
        self::assertStringContainsString('Chercher en profondeur', $this->browser->getCrawler()->filter('[data-slot="levels"]')->text(), 'le niveau qu\'elle suit la nomme');
    }

    public function testWithoutANameGivenByTheApplicationAPurposeIsShownByItsValueAsBefore(): void
    {
        $this->boot();
        $this->record('learning.atelier', 'scripted-light', Outcome::Answered, 1000);

        $this->browser->request('GET', '/ia/taches');
        $row = $this->browser->getCrawler()->filter('[data-task="chat"]');
        self::assertSame('chat', trim($row->filter('summary [data-slot="title"]')->text()));
        self::assertCount(0, $row->filter('code'), 'sans nom donné, la valeur n\'est pas répétée');
        self::assertSame('learning · atelier', trim($this->browser->getCrawler()->filter('[data-task="learning.atelier"] > summary [data-slot="title"]')->text()));
    }

    public function testTheApplicationAddsItsOwnTabsAfterThoseOfThePackageAndItsOwnPageMarksItsTabAsCurrent(): void
    {
        $this->boot(['role' => null, 'tabs' => [['label' => 'Consignes', 'route' => 'app_prompts']]]);

        $this->browser->request('GET', '/ia/');
        $tabs = $this->browser->getCrawler()->filter('.synapse-tabs a');
        self::assertSame('Consignes', $tabs->last()->text(), 'l\'onglet de l\'application vient après ceux du paquet');
        self::assertSame('/consignes', $tabs->last()->attr('href'));
        self::assertSame('Aperçu', $this->browser->getCrawler()->filter('.synapse-tabs a[aria-current="page"]')->text());

        $this->browser->request('GET', '/consignes');
        self::assertSame(200, $this->statusCode());
        self::assertSame('Consignes', $this->browser->getCrawler()->filter('.synapse-tabs a[aria-current="page"]')->text(), 'sa page, posée dans le cadre, marque son onglet sans rien dire');
        self::assertStringContainsString('Les consignes de l\'application.', $this->content());
    }

    public function testEachCountOfCallsThatDidNotSucceedOpensAsManyCalls(): void
    {
        $this->boot();

        foreach (['now', '-3 days', '-20 days', '-60 days'] as $at) {
            foreach ([Outcome::Answered, Outcome::Failed, Outcome::Refused, Outcome::Interrupted, Outcome::Unreadable] as $outcome) {
                $this->record('chat', 'scripted-light', $outcome, 0, error: Outcome::Answered === $outcome ? null : 'raison', at: $at);
            }
        }

        $this->record('chat', 'scripted-strong', Outcome::Failed, 0, error: 'raison');
        $this->record('sorting', 'scripted-light', Outcome::Failed, 0, error: 'raison');

        for ($reason = 0; $reason < 25; ++$reason) {
            $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: 'raison-'.$reason, at: '-20 days');
        }

        $expected = [
            '/ia/' => ['usage=chat' => 9, 'jour=' => 6],
            '/ia/taches?periode=7j' => ['usage=chat' => 9, 'usage=sorting' => 1],
            '/ia/taches?periode=24h' => ['usage=chat' => 5, 'usage=sorting' => 1],
            '/ia/depenses?periode=24h' => ['issue=' => 6],
            '/ia/depenses?periode=7' => ['issue=' => 10],
            '/ia/depenses?periode=30' => ['issue=' => 39],
            '/ia/depenses?periode=90' => ['issue=' => 43],
            '/ia/depenses?periode=7&modele=scripted-strong' => ['modele=scripted-strong' => 1],
            '/ia/depenses?periode=7&usage=sorting&compte=anne' => ['usage=sorting' => 1, 'compte=anne' => 1],
        ];

        foreach ($expected as $page => $links) {
            foreach ($links as $part => $count) {
                $this->browser->request('GET', $page);
                $found = $this->browser->getCrawler()->filter('a[href*="issue="][href*="'.$part.'"]');
                self::assertGreaterThan(0, $found->count(), $page.' : '.$part);
                self::assertMatchesRegularExpression('/(?<!\d)'.$count.'(?!\d)/', $found->first()->ancestors()->first()->ancestors()->first()->text(), $page.' annonce le nombre');

                foreach ($found->each(static fn ($link): string => (string) $link->attr('href')) as $href) {
                    $this->browser->request('GET', $href);
                    $list = $this->browser->getCrawler();
                    self::assertMatchesRegularExpression('/(?<!\d)'.$count.' appels?(?!\w)/', $list->filter('.synapse-toolbar')->text(), $page.' : '.$href);
                    self::assertStringContainsString('Résultat : non abouti (tous)', implode(' | ', $list->filter('.synapse-chip')->each(static fn ($chip): string => $chip->text())));
                    self::assertSame('unsuccessful', $list->filter('#synapse-calls-outcome option[selected]')->attr('value'));
                }
            }
        }
    }

    public function testATaskSaidBrokenSaysHowManyTrialsAskedAgainAfterAQuotaItLeavesOut(): void
    {
        $this->boot();

        foreach (['raison', 'raison', 'raison', QuotaRetry::RETRIED, QuotaRetry::RETRIED] as $error) {
            $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: $error);
        }

        $this->browser->request('GET', '/ia/');
        $alert = $this->browser->getCrawler()->filter('.app-alert[role="alert"]');
        self::assertStringContainsString('3 appels sur 3 n\'ont pas abouti ces sept jours, sans compter 2 essais redemandés après un quota atteint.', $alert->text());

        $this->browser->click($alert->filter('a')->link());
        self::assertStringContainsString('5 appels', $this->browser->getCrawler()->filter('.synapse-toolbar')->text());
    }

    public function testThePeriodOfTheListOfCallsIsAFilterLikeTheOthersAndAnUnreadableOneIsLeftOut(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: 'raison', at: '2026-12-10 23:59:59');
        $kept = $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: 'raison', at: '2026-12-11 00:00:00');
        $this->record('sorting', 'scripted-light', Outcome::Failed, 0, error: 'raison', at: '2026-12-13 00:00:00');
        $chips = fn (): string => implode(' | ', $this->browser->getCrawler()->filter('.synapse-chip')->each(static fn ($chip): string => $chip->text()));
        $total = fn (): string => $this->browser->getCrawler()->filter('.synapse-toolbar')->text();

        $this->browser->request('GET', '/ia/appels', ['periode' => '2026-12-11T00:00/2026-12-13T00:00']);
        self::assertStringContainsString('1 appel', $total());
        self::assertStringContainsString('Période : du 11/12/2026 au 12/12/2026', $chips());
        self::assertSame('2026-12-11T00:00/2026-12-13T00:00', $this->browser->getCrawler()->filter('form input[name="periode"]')->attr('value'), 'filtrer davantage garde la période');

        $this->browser->click($this->browser->getCrawler()->filter('tbody a')->first()->link());
        self::assertStringContainsString($kept->id, (string) $this->browser->getRequest()->getUri());
        $this->browser->click($this->browser->getCrawler()->filter('.synapse-toolbar a')->first()->link());
        self::assertStringContainsString('Période : du 11/12/2026 au 12/12/2026', $chips(), 'le retour garde la période');

        $this->browser->request('GET', '/ia/appels', ['periode' => '2026-12-11T00:00/']);
        self::assertStringContainsString('2 appels', $total());
        self::assertStringContainsString('Période : depuis le 11/12/2026', $chips());

        $this->browser->request('GET', '/ia/appels', ['periode' => '2026-12-11T00:00/', 'jour' => '2026-12-10']);
        self::assertStringContainsString('1 appel', $total());
        self::assertStringNotContainsString('Période', $chips(), 'un jour choisi prend la place de la période');

        foreach (['hier', '2026-12-11', '2026-12-11T00:00/demain', '/', '2026-12-11T00:00/2026-12-12T00:00/x', '2026-12-12T00:00/2026-12-11T00:00', '2026-02-31T00:00/'] as $unreadable) {
            $this->browser->request('GET', '/ia/appels', ['periode' => $unreadable]);
            self::assertSame(200, $this->statusCode());
            self::assertStringContainsString('3 appels', $total(), $unreadable);
            self::assertStringNotContainsString('Période', $chips(), $unreadable);
        }
    }

    public function testTheOnlyModelOfAPeriodKeepsItsNameWhole(): void
    {
        $this->boot();
        $this->record('learning.atelier', 'gemini-3.8-flash', Outcome::Answered, 1000);

        $this->browser->request('GET', '/ia/depenses');

        self::assertStringContainsString('Un seul modèle sur la période : gemini-3.8-flash.', $this->content());
    }

    public function testAnAnswerFoundByAFilterStillShowsAllItsCalls(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: 'raison', run: 'reponse-1', at: '-1 minute');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 1000, run: 'reponse-1');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 1000, run: 'reponse-2');

        foreach ([['issue' => 'unsuccessful'], ['issue' => 'failed'], ['usage' => 'chat'], ['modele' => 'scripted-light']] as $filter) {
            $this->browser->request('GET', '/ia/appels', ['vue' => 'reponses'] + $filter);

            $rows = $this->browser->getCrawler()->filter('tbody tr');
            self::assertCount(1, $rows);
            self::assertStringContainsString('2 appels', $rows->text());
            self::assertStringContainsString('1 échec en route', $rows->text());
            self::assertStringNotContainsString('n\'a pas abouti', $rows->text());
        }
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

    public function testACallLeadsBackToTheListItWasOpenedFromWithItsFiltersItsViewAndItsPage(): void
    {
        $this->boot();
        $this->record('sorting', 'scripted-light', Outcome::Answered, 1000);

        for ($index = 0; $index <= AdminScreen::PAGE; ++$index) {
            $this->record('chat', 'scripted-light', Outcome::Answered, 1000, run: 'reponse-1');
        }

        $back = fn (): string => $this->browser->getCrawler()->filter('.synapse-toolbar a')->first()->attr('href') ?? '';
        $open = function (): void {
            $this->browser->click($this->browser->getCrawler()->filter('tbody a')->first()->link());
            self::assertSame(200, $this->statusCode());
        };

        $this->browser->request('GET', '/ia/appels', ['usage' => 'chat', 'modele' => 'scripted-light', 'page' => '2']);
        $open();
        self::assertSame('/ia/appels?usage=chat&modele=scripted-light&page=2', $back());

        $this->browser->click($this->browser->getCrawler()->filter('nav[aria-label="Rubriques de la trace"] a, section .app-table a')->last()->link());
        self::assertSame('/ia/appels?usage=chat&modele=scripted-light&page=2', $back(), 'un autre appel de la même réponse garde la liste');

        $this->browser->request('GET', '/ia/appels', ['vue' => 'reponses', 'reponse' => 'reponse-1']);
        $open();
        self::assertSame('/ia/appels?reponse=reponse-1&vue=reponses', $back());
        self::assertStringContainsString('← Les réponses', $this->content());

        $this->browser->request('GET', '/ia/appels');
        $open();
        self::assertSame('/ia/appels', $back(), 'sans filtre, l\'adresse reste nue');

        $call = $this->log()->search(new CallQuery(), 1, 0)[0];
        $this->browser->request('GET', '/ia/appels/'.$call->id, ['liste' => ['usage' => ['chat'], 'inconnu' => 'x', 'jour' => '2026-12-26']]);
        self::assertSame('/ia/appels?jour=2026-12-26', $back(), 'seuls les filtres de la liste reviennent');
        $this->browser->request('GET', '/ia/appels/'.$call->id, ['liste' => 'chat']);
        self::assertSame('/ia/appels', $back());
    }

    public function testATraceKeepsTheListItsCallWasOpenedFromWhenChangingSection(): void
    {
        $this->boot();
        $this->gateway()->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Où est la fiche 12 ?')));
        $call = $this->log()->search(new CallQuery(), 1, 0)[0];

        $this->browser->request('GET', '/ia/appels/'.$call->id, ['liste' => ['usage' => 'chat']]);
        $this->browser->click($this->browser->getCrawler()->filter('nav[aria-label="Rubriques de la trace"] a')->eq(1)->link());

        self::assertStringContainsString('Où est la fiche 12 ?', $this->content());
        self::assertSame('/ia/appels?usage=chat', $this->browser->getCrawler()->filter('.synapse-toolbar a')->first()->attr('href'));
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

    public function testEachLimitIsAShortCardWithItsShareUsedAndItsResetAndItsExactValueInItsWindow(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['ceilings'] = ['daily' => 1.5, 'reserve' => ['amount' => 0.5, 'purposes' => ['chat']], 'purposes' => ['sorting' => 0.8], 'gestures' => ['check_note' => ['max' => 3], 'write_note' => ['max' => 10, 'hours' => 24]]];
        $this->boot(settings: $settings);
        $this->record('sorting', 'scripted-light', Outcome::Answered, 300_000);
        $this->service(GestureQuota::class, GestureQuota::class)->record('check_note', 'anne');

        $this->browser->request('GET', '/ia/reglages/limites');

        $crawler = $this->browser->getCrawler();
        $text = static fn ($node): string => trim((string) preg_replace('/\s+/u', ' ', $node->text()));
        self::assertSame(['Dépense', 'Par personne'], $crawler->filter('.synapse-limit-group > h2')->each($text), 'deux titres au plus');
        $card = static fn (string $key): array => [$text($crawler->filter('[data-limit="'.$key.'"] .synapse-limit-name')), $text($crawler->filter('[data-limit="'.$key.'"] [data-slot="used"]')), $text($crawler->filter('[data-limit="'.$key.'"] [data-slot="reset"]'))];
        self::assertSame(['Toute l\'application', '20 % utilisés', 'Réinitialisation à minuit'], $card('daily'));
        self::assertSame(['sorting', '38 % utilisés', 'Réinitialisation à minuit'], $card('purpose-sorting'), 'le plafond d\'une tâche est une carte à jauge');
        self::assertSame(['Chaque réponse', 'pas de limite', 'Vaut pour chaque réponse'], $card('answer'), 'une limite vide se lit « pas de limite »');
        self::assertCount(0, $crawler->filter('[data-limit="answer"] [role="progressbar"]'), 'sans mesure, pas de barre');
        self::assertSame(['Appels au modèle', 'pas de limite', 'Sur la dernière heure'], $card('person_hourly'));
        self::assertSame(['Outils par MCP', 'pas de limite', 'Sur la dernière minute'], $card('mcp_per_minute'));
        self::assertSame(['Check note', '33 % utilisés', 'Réinitialisation à minuit'], $card('gesture-check_note'), 'un geste se lit par la personne qui en a fait le plus');
        self::assertSame(['Write note', '0 % utilisés', 'Sur les dernières 24 h'], $card('gesture-write_note'));
        self::assertStringNotContainsString('USD', $text($crawler->filter('.synapse-limit-group')), 'pas de montant dans les cartes');

        $daily = $text($crawler->filter('dialog#synapse-limit-daily'));
        foreach (['0,30 USD sur 1,50 USD aujourd\'hui', 'Le jour des limites recommence à minuit ('.date_default_timezone_get().')', 'Réserve : 0,50 USD gardés pour', 'les autres tâches s\'arrêtent à 1,00 USD'] as $expected) {
            self::assertStringContainsString($expected, $daily, 'la valeur exacte et la portée vont dans la fenêtre');
        }
        self::assertStringContainsString('0,30 USD sur 0,80 USD aujourd\'hui', $text($crawler->filter('dialog#synapse-limit-purpose-sorting')));
        self::assertStringContainsString('anne : 1', $text($crawler->filter('dialog#synapse-limit-gesture-check-note')));
        foreach (['purpose-sorting', 'gesture-check_note', 'gesture-write_note'] as $key) {
            self::assertStringStartsWith('Détail : ', (string) $crawler->filter('[data-limit="'.$key.'"] button')->attr('aria-label'), 'sans crayon : '.$key);
            self::assertCount(0, $crawler->filter('dialog#synapse-limit-'.str_replace('_', '-', $key).' input'));
        }
    }

    public function testAGestureCountedByThePackageReadsInFrenchAndTheApplicationMayRenameIt(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['ceilings'] = ['gestures' => ['facts_person_changes' => ['max' => 5], 'leave_question' => ['max' => 2], 'Peut-être cocher une note' => ['max' => 3], 'look_up' => ['max' => 9]]];
        $names = fn (): array => $this->browser->getCrawler()->filter('[data-limit^="gesture-"] .synapse-limit-name')->each(static fn ($node): string => trim($node->text()));

        $this->boot(settings: $settings);
        $this->browser->request('GET', '/ia/reglages/limites');
        self::assertEqualsCanonicalizing(['Informations corrigées par l\'assistant', 'Questions laissées par l\'assistant', 'Peut-être cocher une note', 'Look up'], $names(), 'un nom qui est déjà une phrase reste tel quel');

        $this->kernel->shutdown();
        $this->boot(synapse: ['gesture_names' => ['facts_person_changes' => 'Ce que je sais de toi, corrigé', 'look_up' => 'Fiches ouvertes']], settings: $settings);
        $this->browser->request('GET', '/ia/reglages/limites');
        self::assertEqualsCanonicalizing(['Ce que je sais de toi, corrigé', 'Questions laissées par l\'assistant', 'Peut-être cocher une note', 'Fiches ouvertes'], $names());
    }

    public function testTheCeilingOfTheMonthOfEachPersonIsSetOnScreenAndShowsWhoSpentWhat(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['ceilings'] = ['accounts' => ['purposes' => ['sorting' => 0.8]]];
        $this->boot(settings: $settings);
        $this->browser->request('GET', '/ia/reglages/limites');
        self::assertStringContainsString('pas de limite', $this->browser->getCrawler()->filter('[data-limit="account_monthly"]')->text());
        $this->browser->request('POST', '/ia/reglages/limites', ['_token' => $this->token(), 'account_monthly' => '1e999']);
        self::assertSame(422, $this->statusCode(), 'un montant sans fin se refuse');

        foreach (['anne' => 1_000_000, 'paul' => 2_000_000] as $account => $micros) {
            $this->service('test.call_log', CallLog::class)->record(new CallRecord(Uuid::v7()->toRfc4122(), 'sorting', Role::Standard, 'claude-test', 'global', new \DateTimeImmutable(), 800, Outcome::Answered, 100, 0, 0, 20, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, null, $account, null, null));
        }

        $this->browser->request('GET', '/ia/reglages/limites');
        self::assertStringContainsString('paul : 2,00 USD, anne : 1,00 USD.', $this->browser->getCrawler()->filter('dialog#synapse-limit-account-monthly')->text(), 'la dépense se lit avant de choisir une limite');
        $this->browser->request('POST', '/ia/reglages/limites', ['_token' => $this->token(), 'account_monthly' => '2,5']);
        self::assertSame(2.5, $this->store()->current()?->document['ceilings']['accounts']['monthly']);

        $this->browser->request('GET', '/ia/reglages/limites');
        $crawler = $this->browser->getCrawler();
        self::assertStringContainsString('80 % utilisés', $crawler->filter('[data-limit="account_monthly"]')->text(), 'la barre suit la personne qui a le plus dépensé');
        $dialog = $crawler->filter('dialog#synapse-limit-account-monthly');
        self::assertStringContainsString('Dépensé : paul : 2,00 USD, anne : 1,00 USD.', $dialog->text());
        self::assertSame('2,5', $dialog->filter('input[name="account_monthly"]')->attr('value'));

        $this->browser->request('POST', '/ia/reglages/limites', ['_token' => $this->token(), 'account_monthly' => '']);
        $accounts = $this->store()->current()?->document['ceilings']['accounts'];
        self::assertArrayNotHasKey('monthly', $accounts, 'vide : pas de limite');
        self::assertSame(['sorting' => 0.8], $accounts['purposes'], 'les autres plafonds par personne restent');

        $this->browser->request('POST', '/ia/reglages/limites', ['_token' => $this->token(), 'account_monthly' => 'beaucoup']);
        self::assertSame(422, $this->statusCode());
        self::assertNotNull($this->browser->getCrawler()->filter('dialog#synapse-limit-account-monthly')->attr('open'));
    }

    public function testAGaugeTurnsOrangeThenRedAsItsLimitComesNear(): void
    {
        foreach ([[300_000, 'accent'], [1_100_000, 'warning'], [1_400_000, 'danger']] as [$spent, $tone]) {
            $settings = SynapseTestKernel::settings();
            $settings['ceilings'] = ['daily' => 1.5];
            $this->boot(settings: $settings);
            $this->record('sorting', 'scripted-light', Outcome::Answered, $spent);

            $this->browser->request('GET', '/ia/reglages/limites');

            self::assertSame($tone, $this->browser->getCrawler()->filter('[data-limit="daily"] [role="progressbar"]')->attr('data-tone'), $spent.' micros sur 1,50 USD');
        }
    }

    public function testEachLimitSetOnScreenHasAPencilThatOpensItsOwnWindowAndSavesItAsANewVersionWithoutTouchingTheOthers(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['ceilings'] = ['daily' => 1.5, 'person_hourly' => 20];
        $this->boot(settings: $settings);
        $before = \count($this->store()->history());

        $this->browser->request('GET', '/ia/reglages/limites');
        $crawler = $this->browser->getCrawler();
        self::assertCount(0, $crawler->filter('.synapse-limits input:not([type="hidden"])')->reduce(static fn ($input): bool => null === $input->closest('dialog')), 'aucun champ dans la page elle-même');
        foreach (['daily' => 'synapse-limit-daily', 'answer' => 'synapse-limit-answer', 'person_hourly' => 'synapse-limit-person-hourly', 'mcp_per_minute' => 'synapse-limit-mcp-per-minute'] as $limit => $id) {
            $pencil = $crawler->filter('[data-limit="'.$limit.'"] button[data-action="dialog#open"]');
            self::assertCount(1, $pencil, 'un crayon par limite : '.$limit);
            self::assertStringStartsWith('Modifier : ', (string) $pencil->attr('aria-label'));
            self::assertSame($id, $pencil->attr('data-dialog-id-param'));
            $dialog = $crawler->filter('dialog#'.$id);
            self::assertNull($dialog->attr('open'), 'la fenêtre s\'ouvre au crayon');
            self::assertCount(1, $dialog->filter('form input[name="'.$limit.'"]'), 'sa fenêtre ne porte que sa limite');
            self::assertCount(1, $dialog->filter('form input[name="note"]'));
            self::assertCount(1, $dialog->filter('button[type="submit"]:contains("Enregistrer")'));
            self::assertCount(1, $dialog->filter('button[data-action="dialog#close"]:contains("Annuler")'));
        }
        self::assertSame('Vide : pas de limite. 0 : aucun appel ne part.', $crawler->filter('#synapse-limit-daily-hint')->text(), 'zéro bloque, il ne lève pas la limite');
        self::assertSame('Vide : pas de limite.', $crawler->filter('#synapse-limit-person-hourly-hint')->text());
        self::assertSame('Vide : pas de limite.', $crawler->filter('#synapse-limit-answer-hint')->text(), 'la limite d\'une réponse laisse partir son premier appel');
        self::assertStringContainsString('allers-retours', $crawler->filter('dialog#synapse-limit-answer')->text(), 'l\'explication passe dans la fenêtre de sa limite');
        self::assertStringContainsString('En vigueur : la version du', $this->content());
        self::assertCount(1, $crawler->filter('a[href="/ia/reglages/versions?depuis=limits"]'));

        $this->browser->request('POST', '/ia/reglages/limites', ['_token' => $this->token(), 'answer' => '0,2', 'note' => 'Une réponse au plus 20 centimes']);

        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages/limites?enregistre=1'));
        $current = $this->store()->current();
        self::assertCount($before + 1, $this->store()->history(), 'l\'enregistrement fait une version');
        self::assertSame('Une réponse au plus 20 centimes', $current?->note);
        self::assertSame(0.2, $current->document['ceilings']['answer']);
        self::assertSame(1.5, $current->document['ceilings']['daily'], 'les autres limites restent');
        self::assertSame(20, $current->document['ceilings']['person_hourly']);

        $this->browser->request('POST', '/ia/reglages/limites', ['_token' => $this->token(), 'person_hourly' => '']);
        self::assertNull($this->store()->current()?->document['ceilings']['person_hourly'], 'vide : pas de limite');

        $this->browser->request('POST', '/ia/reglages/limites', ['_token' => $this->token(), 'daily' => 'beaucoup']);
        self::assertSame(422, $this->statusCode());
        $refused = $this->browser->getCrawler()->filter('dialog#synapse-limit-daily');
        self::assertNotNull($refused->attr('open'), 'la fenêtre refusée reste ouverte');
        self::assertSame('beaucoup', $refused->filter('input[name="daily"]')->attr('value'));
    }

    public function testTheSettingsAreSplitIntoModelsLimitsAndFeaturesTabsAndEachShowsOnlyItsOwn(): void
    {
        $this->boot();

        $this->browser->request('GET', '/ia/reglages');
        $models = $this->content();
        self::assertStringContainsString('Les niveaux', $models);
        self::assertStringContainsString('Les exceptions', $models);
        self::assertStringNotContainsString('Ajouter un modèle', $models, 'le catalogue a sa propre vue');
        self::assertCount(0, $this->browser->getCrawler()->filter('input[name="daily"]'));
        self::assertCount(0, $this->browser->getCrawler()->filter('select[name^="features"]'));

        $this->browser->request('GET', '/ia/reglages/limites');
        $limits = $this->content();
        self::assertSame(['Dépense', 'Par personne'], $this->browser->getCrawler()->filter('.synapse-limit-group > h2')->each(static fn ($title): string => trim($title->text())));
        self::assertStringNotContainsString('Les freins', $limits);
        self::assertStringNotContainsString('Les plafonds', $limits);
        self::assertCount(0, $this->browser->getCrawler()->filter('select[name^="roles"]'));

        $this->browser->request('GET', '/ia/reglages/fonctions');
        self::assertGreaterThan(0, $this->browser->getCrawler()->filter('select[name^="features"]')->count());
        self::assertCount(0, $this->browser->getCrawler()->filter('select[name^="roles"]'));
        self::assertSame('Outils et options', trim($this->browser->getCrawler()->filter('.synapse-tabs [aria-current="page"]')->text()));
    }

    public function testTextLevelsAndOutputTypesAreShownApartAndTheCatalogueSaysWhatEachModelCanDo(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages');
        $names = fn (string $slot): array => $this->browser->getCrawler()->filter('[data-slot="'.$slot.'"] .synapse-choice-name > strong')->each(static fn ($name): string => $name->text());

        self::assertSame(['Rapide', 'Courant', 'Puissant'], $names('levels'), 'la puissance du texte a son groupe');
        self::assertSame(['Voix'], $names('others'), 'le type de sortie a le sien, et seuls les types que l\'application emploie y figurent');
        self::assertSame('Voix', $this->browser->getCrawler()->filter('[data-slot="others"] h2')->text());

        $this->browser->request('GET', '/ia/reglages/catalogue');
        self::assertStringContainsString('Claude Haiku 4.5', $this->content());
        self::assertStringContainsString('aria-label="lit les images"', $this->content(), 'les compétences d\'un modèle connu se lisent en icônes, nommées pour qui ne les reconnaît pas');
        self::assertStringContainsString('non renseigné', $this->content(), 'on dit quand on ne sait pas');
    }

    public function testTheModelListsAreSortedByMakerAndEachLevelOffersTheModelsThatSuitIt(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages');
        $crawler = $this->browser->getCrawler();

        self::assertContains('Anthropic', $crawler->filter('select[name="roles[standard][model]"] optgroup')->each(static fn ($group): string => (string) $group->attr('label')), 'les modèles se rangent par fournisseur');
        self::assertCount(1, $crawler->filter('select[name="roles[standard][fallback]"]'), 'chaque niveau a son choix de modèle de secours');
        self::assertSame('Aucun', trim($crawler->filter('select[name="roles[standard][fallback]"] option')->first()->text()));
        self::assertCount(1, $crawler->filter('select[name="roles[standard][fallback2]"]'), 'et celui du modèle qui prend le relais du secours');

        $this->browser->request('GET', '/ia/reglages?a-part=chat');
        self::assertCount(1, $this->browser->getCrawler()->filter('select[name="purposes[chat][fallback]"]'), 'une tâche réglée à part aussi');
    }

    public function testEachTaskIsReadUnderItsLevelAndOnlyTheOnesThatDepartFromItHaveALineOfTheirOwn(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages');
        $crawler = $this->browser->getCrawler();

        self::assertStringContainsString('sorting', $crawler->filter('[data-choice="light"] .synapse-choice-tasks')->text(), 'le niveau dit les tâches qui le suivent');
        self::assertCount(0, $crawler->filter('[data-slot="apart"] .synapse-choice'), 'sans exception, aucune ligne');
        self::assertStringContainsString('chaque tâche suit son niveau', $crawler->filter('[data-slot="apart"]')->text());
        self::assertCount(1, $crawler->filter('select[name="a-part"] option[value="sorting"]'), 'une tâche peut être réglée à part');

        $this->browser->submit($crawler->filter('#synapse-apart-form')->form(), ['a-part' => 'sorting']);
        $opened = $this->browser->getCrawler()->filter('[data-choice="sorting"]');
        self::assertNotNull($opened->attr('open'), 'choisie, elle se montre ouverte, prête à régler');
        self::assertCount(0, $opened->filter('button[name="release"]'), 'sans rien à elle, il n\'y a rien à rendre');

        $this->editor()->save(['purposes' => ['sorting' => ['model' => 'scripted-strong']]] + SynapseTestKernel::settings(), 'compte-7');
        $this->browser->request('GET', '/ia/reglages');
        $crawler = $this->browser->getCrawler();
        self::assertSame(['sorting'], $crawler->filter('[data-slot="apart"] .synapse-choice')->each(static fn ($row): string => (string) $row->attr('data-choice')));
        self::assertStringNotContainsString('sorting', $crawler->filter('[data-slot="levels"] .synapse-choice-tasks')->text(), 'elle ne se lit plus sous son niveau');
        self::assertSame('Niveau prévu : rapide.', trim($crawler->filter('[data-choice="sorting"] [data-slot="planned"]')->text()));
        self::assertNull($crawler->filter('[data-choice="sorting"]')->attr('open'), 'la page reste repliée');
    }

    public function testATaskSetApartGoesBackToItsLevelInOneGesture(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class]);
        $this->editor()->save(['purposes' => [
            'chat' => ['model' => 'scripted-strong', 'thinking' => 'high', 'searches' => 3, 'stages' => ['quick' => ['role' => 'strong']]],
            'wake' => ['thinking' => 'low'],
        ]] + SynapseTestKernel::settings(), 'compte-7');

        $this->browser->request('GET', '/ia/reglages');
        $form = $this->browser->getCrawler()->filter('form.app-stack')->form();
        $this->browser->request('POST', '/ia/reglages', ['release' => 'chat'] + $form->getPhpValues());
        $chat = $this->store()->current()?->document['purposes']['chat'] ?? [];

        self::assertNull($chat['model']);
        self::assertNull($chat['thinking']);
        self::assertSame(3, $chat['searches'], 'ce qui n\'est pas son modèle reste');
        self::assertSame('strong', $chat['stages']['quick']['role'], 'ses étages aussi');

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'release' => 'chat/quick']);
        self::assertArrayNotHasKey('quick', $this->store()->current()?->document['purposes']['chat']['stages'] ?? []);

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'release' => 'wake']);
        self::assertArrayNotHasKey('wake', $this->store()->current()?->document['purposes'] ?? [], 'rien d\'autre à elle : elle quitte les réglages');
    }

    public function testTheEnterKeySavesTheModelsPageAndGivesNoTaskBackToItsLevel(): void
    {
        $this->boot();
        $this->editor()->save(['purposes' => ['sorting' => ['model' => 'scripted-strong', 'thinking' => 'high']]] + SynapseTestKernel::settings(), 'compte-7');
        $this->browser->request('GET', '/ia/reglages');
        $crawler = $this->browser->getCrawler();
        $buttons = $crawler->filter('form.app-stack')->filter('button:not([type="button"]), input[type="submit"], input[type="image"]');

        self::assertCount(1, $crawler->filter('button[name="release"][value="sorting"]'));
        self::assertNull($buttons->first()->attr('name'), 'la touche Entrée joue le premier bouton d\'envoi du formulaire');

        $this->browser->submit($buttons->first()->form(), ['note' => 'une raison']);
        self::assertSame('scripted-strong', $this->store()->current()?->document['purposes']['sorting']['model'] ?? null);
        self::assertSame('high', $this->store()->current()->document['purposes']['sorting']['thinking'] ?? null);
    }

    public function testAFormThatSendsOnlyAPartOfALineErasesNothingElseOfIt(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class]);
        $this->editor()->save([
            'presets' => ['econome' => ['label' => 'Économe', 'model' => 'scripted-light', 'thinking' => 'low']],
            'purposes' => ['chat' => ['stages' => ['quick' => ['role' => 'strong', 'thinking' => 'low'], 'tools' => ['preset' => 'econome']]]],
        ] + SynapseTestKernel::settings(), 'compte-7');

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(),
            'presets' => ['econome' => ['model' => 'scripted-strong']],
            'purposes' => ['chat' => ['stages' => ['quick' => ['thinking' => 'high'], 'tools' => ['thinking' => 'medium']]]],
        ]);
        $document = $this->store()->current()->document ?? [];

        self::assertSame('scripted-strong', $document['presets']['econome']['model'] ?? null);
        self::assertSame('low', $document['presets']['econome']['thinking'] ?? null);
        self::assertSame('strong', $document['purposes']['chat']['stages']['quick']['role'] ?? null);
        self::assertSame('high', $document['purposes']['chat']['stages']['quick']['thinking'] ?? null);
        self::assertSame('econome', $document['purposes']['chat']['stages']['tools']['preset'] ?? null);
    }

    public function testALineSaysTheThinkingTheModelReallyDoesNotTheOneAsked(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['models']['ouvert'] = ['family' => 'openai'] + $settings['models']['scripted-light'];
        $settings['roles']['strong'] = ['model' => 'ouvert', 'thinking' => 'high'];
        $this->boot(settings: $settings);
        $this->browser->request('GET', '/ia/reglages');

        self::assertStringContainsString('au choix du modèle', $this->browser->getCrawler()->filter('[data-choice="strong"] .synapse-choice-state')->text(), 'la réflexion de cette famille ne se règle pas');
        self::assertStringContainsString('légère', $this->browser->getCrawler()->filter('[data-choice="light"] .synapse-choice-state')->text());
    }

    public function testALineSaysWhatServesBeforeItIsOpenedFallbacksIncluded(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['roles']['light'] = ['model' => 'scripted-light', 'fallbacks' => ['scripted-strong'], 'thinking' => 'low'];
        $settings['purposes'] = ['sorting' => ['thinking' => 'high']];
        $this->boot(settings: $settings);
        $this->browser->request('GET', '/ia/reglages');
        $said = fn (string $row): string => trim((string) preg_replace('/\\s+/u', ' ', $this->browser->getCrawler()->filter('[data-choice="'.$row.'"] .synapse-choice-state')->text()));

        self::assertStringContainsString('scripted-light', $said('light'));
        self::assertStringContainsString('Réflexion : légère', $said('light'));
        self::assertStringContainsString('Secours : scripted-strong', $said('light'));
        self::assertStringContainsString('Secours : scripted-strong', $said('sorting'), 'une tâche sans modèle à elle dit les secours de son niveau');
        self::assertStringContainsString('Réflexion : poussée', $said('sorting'));
        self::assertStringContainsString('Seule la réflexion change.', $this->browser->getCrawler()->filter('[data-choice="sorting"] [data-slot="planned"]')->text());
    }

    public function testATaskWithoutAModelOfItsOwnKeepsNoFallbackBecauseNothingWouldUseIt(): void
    {
        $this->boot();
        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'purposes' => ['sorting' => ['model' => '', 'fallback' => 'scripted-strong', 'fallback2' => '', 'thinking' => 'low']]]);
        $sorting = $this->store()->current()?->document['purposes']['sorting'] ?? [];

        self::assertSame('low', $sorting['thinking'] ?? null);
        self::assertSame([], $sorting['fallbacks'] ?? []);
    }

    public function testSettingAStageAloneNeverErasesTheModelOfItsTask(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class]);
        $this->editor()->save(['purposes' => ['chat' => ['model' => 'scripted-strong', 'thinking' => 'low']]] + SynapseTestKernel::settings(), 'compte-7');
        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'purposes' => ['chat' => ['stages' => ['quick' => ['role' => '', 'model' => 'scripted-light', 'thinking' => '', 'fallback' => 'scripted-strong', 'fallback2' => '']]]]]);
        $chat = $this->store()->current()?->document['purposes']['chat'] ?? [];

        self::assertSame('scripted-strong', $chat['model'] ?? null);
        self::assertSame('low', $chat['thinking'] ?? null);
        self::assertSame('scripted-light', $chat['stages']['quick']['model'] ?? null);
        self::assertSame(['scripted-strong'], $chat['stages']['quick']['fallbacks'] ?? null, 'un étage a ses propres secours');
    }

    public function testTheSecondFallbackIsChosenOnTheFormAndThoseBeyondItAreKept(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['models'] += ['troisieme' => $settings['models']['scripted-light'], 'quatrieme' => $settings['models']['scripted-light']];
        $settings['roles']['standard'] = ['model' => 'scripted-light', 'fallbacks' => ['scripted-strong', 'troisieme', 'quatrieme']];
        $this->boot(settings: $settings);
        $save = function (string $first, string $second): array {
            $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'roles' => ['standard' => ['model' => 'scripted-light', 'thinking' => '', 'fallback' => $first, 'fallback2' => $second]]]);

            return $this->store()->current()?->document['roles']['standard']['fallbacks'] ?? [];
        };

        self::assertSame(['troisieme', 'scripted-strong', 'quatrieme'], $save('troisieme', 'scripted-strong'), 'le secours que la page ne montre pas reste derrière');
        self::assertSame(['scripted-strong', 'quatrieme'], $save('', 'scripted-strong'), 'un seul choisi passe en tête');
        self::assertSame([], $save('', ''), 'aucun des deux : plus de secours');
    }

    public function testTheFallbackModelOfALevelIsChosenOnTheFormAndSurvivesAChangeOfItsModel(): void
    {
        $this->boot();
        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'roles' => ['standard' => ['model' => 'scripted-light', 'thinking' => '', 'fallback' => 'scripted-strong']]]);
        self::assertSame(['scripted-strong'], $this->store()->current()?->document['roles']['standard']['fallbacks'] ?? []);

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'roles' => ['standard' => ['model' => 'scripted-strong', 'thinking' => '', 'fallback' => 'scripted-light']]]);
        self::assertSame(['scripted-light'], $this->store()->current()?->document['roles']['standard']['fallbacks'] ?? [], 'le secours choisi vaut après le changement de modèle');

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'roles' => ['standard' => ['model' => 'scripted-strong', 'thinking' => '', 'fallback' => '']]]);
        self::assertSame([], $this->store()->current()?->document['roles']['standard']['fallbacks'] ?? [], 'aucun secours : le niveau n\'en a plus');
    }

    public function testAThinkingThatTheFallbackCannotSetIsSavedFromTheScreenWithItsWarning(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['models']['open'] = ['platform' => 'test.platform', 'family' => 'openai', 'prices' => $settings['models']['scripted-light']['prices']];
        $this->boot(settings: $settings);

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'roles' => ['standard' => ['model' => 'scripted-light', 'thinking' => 'low', 'fallback' => 'open']]]);
        $kept = $this->store()->current()->document['roles']['standard'] ?? [];
        self::assertSame(['open'], $kept['fallbacks']);
        self::assertSame('low', $kept['thinking']);

        $this->browser->request('GET', '/ia/reglages');
        self::assertStringContainsString('Le niveau « standard » demande un effort de réflexion que le modèle « open » ne sait pas régler : il répond sans ce réglage.', $this->browser->getCrawler()->filter('.app-alert[data-tone="warning"]')->text());

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'purposes' => ['chat' => ['model' => 'open', 'thinking' => 'high', 'fallback' => '']]]);
        $this->browser->request('GET', '/ia/taches');
        self::assertStringNotContainsString('réflexion poussée', $this->browser->getCrawler()->filter('[data-task="chat"] [data-slot="set-model"]')->text(), 'l\'onglet « Tâches » ne montre pas un effort qui ne part pas');
    }

    public function testTheTasksTabShowsTheThinkingLevelThatAGeminiModelReallyReceives(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['models']['flash'] = ['model' => 'gemini-3.8-flash', 'platform' => 'test.platform', 'family' => 'gemini', 'region' => 'eu', 'prices' => $settings['models']['scripted-light']['prices']];
        $settings['roles']['standard'] = ['model' => 'flash', 'thinking' => 'minimal'];
        $this->boot(settings: $settings);

        $this->browser->request('GET', '/ia/taches');
        $shown = $this->browser->getCrawler()->filter('[data-task="chat"] [data-slot="set-model"]')->text();
        self::assertStringContainsString('réflexion légère', $shown);
        self::assertStringNotContainsString('réflexion minimale', $shown);
    }

    public function testThePresetsOfTheApplicationAreShownAndSetLikeTheStartingOnesAndATaskCanBeGivenOne(): void
    {
        $price = ['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0];
        $settings = SynapseTestKernel::settings();
        $settings['presets'] = ['econome' => ['label' => 'Économe', 'model' => 'flash', 'fallbacks' => ['haiku']]];
        $settings['models'] += [
            'flash' => ['model' => 'gemini-3.8-flash', 'platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => [$price]],
            'haiku' => ['model' => 'claude-haiku-4-5', 'platform' => 'test.platform', 'family' => 'claude', 'prices' => [$price]],
        ];
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class], settings: $settings);
        $this->browser->request('GET', '/ia/reglages?a-part=chat');
        $crawler = $this->browser->getCrawler();

        $row = $crawler->filter('[data-slot="levels"] [data-choice="econome"]');
        self::assertSame('Économe', $row->filter('.synapse-choice-name > strong')->text());
        self::assertSame('flash', $row->filter('select[name="presets[econome][model]"] option[selected]')->attr('value'));
        self::assertStringContainsString('n\'écoute pas l\'audio, ce que fait « flash »', $row->filter('[data-slot="gap"]')->text(), 'un secours qui sait moins que le modèle se signale à côté de lui');
        self::assertCount(1, $crawler->filter('select[name="purposes[chat][preset]"] option[value="econome"]'), 'une tâche peut prendre un niveau de l\'application');
        $this->browser->request('GET', '/ia/reglages?a-part=chat/quick');
        self::assertCount(1, $this->browser->getCrawler()->filter('select[name="purposes[chat][stages][quick][role]"] option[value="econome"]'), 'un étage aussi');

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'presets' => ['econome' => ['model' => 'haiku', 'thinking' => 'low', 'fallback' => '']], 'purposes' => ['chat' => ['preset' => 'econome', 'model' => '', 'thinking' => '', 'stages' => ['quick' => ['role' => 'econome', 'model' => '', 'thinking' => '']]]]]);
        $document = $this->store()->current()->document ?? [];

        self::assertEquals(['label' => 'Économe', 'model' => 'haiku', 'fallbacks' => [], 'thinking' => 'low'], $document['presets']['econome']);
        self::assertSame('econome', $document['purposes']['chat']['preset']);
        self::assertSame('econome', $document['purposes']['chat']['stages']['quick']['preset']);
        self::assertNull($document['purposes']['chat']['stages']['quick']['role']);
    }

    public function testAModelSetAsideIsShownWithItsPauseAndCanBeRetriedAtOnce(): void
    {
        $this->boot();
        $rests = $this->service('test.model_rests', ModelRests::class);
        $now = new \DateTimeImmutable();
        $rests->failed('scripted-strong', ProviderFailure::Denied, $now, static fn (): \DateInterval => new \DateInterval('PT1H'));

        $this->browser->request('GET', '/ia/');
        $line = $this->browser->getCrawler()->filter('[data-slot="rests"] [data-model="scripted-strong"]');
        $until = $now->modify('+1 hour');
        self::assertStringContainsString('scripted-strong mis de côté jusqu\'à '.$until->format($until->format('Y-m-d') === $now->format('Y-m-d') ? 'G \h i' : 'd/m à G \h i').' après 1 échec de suite', $line->text(), 'le jour se dit quand la pause finit le lendemain');

        $this->browser->request('GET', '/ia/reglages');
        self::assertStringContainsString('mis de côté', $this->browser->getCrawler()->filter('[data-choice="strong"]')->text(), 'le niveau qui le nomme le dit');

        $this->browser->submit($this->browser->getCrawler()->filter('[data-slot="rests"] form')->form());
        self::assertFalse($rests->all()['scripted-strong']->restsAt(new \DateTimeImmutable('+1 second')), 'le prochain appel le réessaie');
        $this->browser->followRedirect();
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-slot="rests"] form'));
    }

    public function testTheLevelsTabShowsWhatATaskNeedsAndOffersOnlyTheModelsThatCanDoIt(): void
    {
        $this->boot(synapse: ['purposes' => AbleTestPurpose::class]);
        $price = ['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0];
        $this->editor()->save([
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'claude-haiku-4-5'], 'standard' => ['model' => 'claude-haiku-4-5']],
            'models' => [
                'claude-haiku-4-5' => ['platform' => 'test.platform', 'family' => 'claude', 'region' => 'global', 'prices' => [$price]],
                'gemini-3.5-flash-lite' => ['platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => [$price]],
                'maison-7b' => ['platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => [$price]],
            ],
            'purposes' => ['watch' => ['model' => 'claude-haiku-4-5']],
            'ceilings' => ['daily' => 1.5],
        ], 'compte-7');

        $this->browser->request('GET', '/ia/reglages?a-part=listen');
        $crawler = $this->browser->getCrawler();

        self::assertSame('Modèles', trim($crawler->filter('.synapse-tabs [aria-current="page"]')->text()));
        $listen = $crawler->filter('[data-choice="listen"] summary');
        self::assertStringContainsString('Écouter un vocal', $listen->text());
        self::assertStringContainsString('a besoin de : écoute l\'audio', $listen->text(), 'ses besoins se lisent en clair');
        self::assertCount(1, $listen->filter('.synapse-need .synapse-icon'), 'avec l\'icône du catalogue');

        $unable = $crawler->filter('select[name="purposes[listen][model]"] option[value="claude-haiku-4-5"]');
        self::assertNotNull($unable->attr('disabled'), 'un modèle qui ne sait pas ne se choisit pas');
        self::assertStringContainsString('ne sait pas : écoute l\'audio', $unable->text());
        self::assertNull($crawler->filter('select[name="purposes[listen][model]"] option[value="gemini-3.5-flash-lite"]')->attr('disabled'), 'un modèle qui sait se choisit');
        self::assertNull($crawler->filter('select[name="purposes[listen][model]"] option[value="maison-7b"]')->attr('disabled'), 'un modèle dont on ne sait rien se choisit');
        self::assertNull($crawler->filter('select[name="purposes[listen][fallback]"] option[value="gemini-3.5-flash-lite"]')->attr('disabled'), 'le modèle de secours aussi');

        $this->browser->request('GET', '/ia/reglages?a-part=plain');
        $crawler = $this->browser->getCrawler();
        self::assertNull($crawler->filter('select[name="purposes[plain][model]"] option[value="claude-haiku-4-5"]')->attr('disabled'), 'une tâche sans besoin les propose tous');

        $kept = $crawler->filter('select[name="purposes[watch][model]"] option[value="claude-haiku-4-5"]');
        self::assertNotNull($kept->attr('selected'), 'un modèle déjà choisi qui ne sait pas reste choisi, pour qu\'enregistrer ne change rien en silence');
        self::assertNull($kept->attr('disabled'));
        self::assertStringContainsString('ne sait pas : regarde la vidéo', $kept->text());
    }

    public function testAModelOfTheCatalogueIsActivatedWithItsPriceAndTheMakersPlatformThenDeactivated(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages/catalogue');
        self::assertCount(1, $this->browser->getCrawler()->filter('tr:contains("claude-haiku-4-5") input[type="checkbox"]:not([checked])'), 'un modèle inactif a un interrupteur éteint');

        $this->browser->request('POST', '/ia/reglages/catalogue/bascule', ['_token' => $this->token(), 'id' => 'claude-haiku-4-5', 'enable' => '1']);
        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages/catalogue?enregistre=1'));
        $document = $this->store()->current()?->document;

        self::assertSame('claude-haiku-4-5', $document['models']['claude-haiku-4-5']['model'] ?? null);
        self::assertSame('test.platform', $document['models']['claude-haiku-4-5']['platform'] ?? null, 'la plateforme des autres modèles de la même famille');
        self::assertSame(1.0, $document['models']['claude-haiku-4-5']['prices'][0]['input'] ?? null);
        self::assertSame(5.0, $document['models']['claude-haiku-4-5']['prices'][0]['output'] ?? null);

        $this->browser->request('GET', '/ia/reglages/catalogue');
        self::assertCount(1, $this->browser->getCrawler()->filter('tr:contains("claude-haiku-4-5") input[type="checkbox"][checked]'), 'un modèle actif a un interrupteur allumé');

        $this->browser->request('POST', '/ia/reglages/catalogue/bascule', ['_token' => $this->token(), 'id' => 'claude-haiku-4-5', 'enable' => '0']);
        self::assertArrayNotHasKey('claude-haiku-4-5', $this->store()->current()?->document['models'] ?? [], 'un modèle que personne ne choisit sort des réglages');
    }

    public function testAnOvhKeyIsEnoughToChooseItsModelsInTheCatalogueWithTheirPricesInEuros(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['exchange_rates'] = ['EUR' => 1.1];
        $settings['models']['empreintes'] = ['model' => 'gemini-embedding-2', 'platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => $settings['models']['scripted-light']['prices']];
        $settings['roles']['embedding'] = ['model' => 'empreintes'];
        $this->boot(synapse: ['purposes' => EmbeddingPurpose::class, 'ovh' => ['api_key' => 'cle-de-test']], settings: $settings);
        $this->browser->request('GET', '/ia/reglages/catalogue');
        $row = $this->browser->getCrawler()->filter('tbody tr:contains("GPT-OSS 120B")');

        self::assertSame('0,08 EUR', trim($row->filter('td[data-label="Envoi"]')->text()));
        self::assertSame('0,40 EUR', trim($row->filter('td[data-label="Réponse"]')->text()));
        self::assertSame('via OVHcloud · Europe', $row->filter('td[data-label="Fournisseur"] [data-tooltip]')->attr('data-tooltip'));

        foreach (['gpt-oss-120b', 'bge-m3'] as $id) {
            $this->browser->request('POST', '/ia/reglages/catalogue/bascule', ['_token' => $this->token(), 'id' => $id, 'enable' => '1']);
            self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages/catalogue?enregistre=1'), $id);
            $model = $this->store()->current()?->document['models'][$id] ?? [];
            self::assertSame(['synapse.platform.ovh', 'openai', 'eu', 'EUR'], [$model['platform'] ?? null, $model['family'] ?? null, $model['region'] ?? null, $model['prices'][0]['currency'] ?? null], $id);
        }

        $this->browser->request('GET', '/ia/reglages');
        self::assertCount(1, $this->browser->getCrawler()->filter('select[name="roles[embedding][model]"] option[value="bge-m3"]'), 'l\'empreinte se choisit pour son niveau');
    }

    public function testWithoutAnOvhKeyTheCatalogueOffersNoneOfItsModelsEvenBesideAnotherOpenModel(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['models']['ouvert'] = ['model' => 'openai/gpt-oss-120b-maas', 'platform' => 'test.platform', 'family' => 'openai', 'region' => 'eu', 'prices' => $settings['models']['scripted-light']['prices']];
        $this->boot(settings: $settings);
        $this->browser->request('GET', '/ia/reglages/catalogue');

        self::assertStringNotContainsString('GPT-OSS 120B', $this->content());
        self::assertStringNotContainsString('bge-m3', $this->content());
    }

    public function testAModelStillChosenByALevelCannotBeDeactivatedFromTheCatalogue(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages/catalogue');
        $switch = $this->browser->getCrawler()->filter('tr:contains("scripted-strong-5-5") input[type="checkbox"]');
        self::assertNotNull($switch->attr('disabled'), 'l\'interrupteur d\'un modèle choisi est grisé');
        self::assertStringContainsString('sert à', (string) $switch->closest('label')?->attr('data-tooltip'), 'la bulle dit à quoi il sert');

        $this->browser->request('POST', '/ia/reglages/catalogue/bascule', ['_token' => $this->token(), 'id' => 'scripted-strong-5-5', 'enable' => '0']);

        self::assertSame(422, $this->browser->getResponse()->getStatusCode());
        self::assertArrayHasKey('scripted-strong', $this->store()->current()?->document['models'] ?? [], 'le modèle reste dans les réglages');
    }

    public function testAPlatformNamedByTheApplicationIsShownAsTheProviderOfItsModels(): void
    {
        $this->boot(synapse: ['platforms' => ['test.platform', 'app.platform.by-plan'], 'platform_labels' => ['app.platform.by-plan' => 'Abonnement']], settings: self::sameModelTwice(), services: ['app.platform.by-plan' => ScriptedPlatform::class]);
        $this->browser->request('GET', '/ia/reglages/catalogue?q=claude-haiku-4-5');
        $makers = $this->browser->getCrawler()->filter('tbody td[data-label="Fournisseur"] [data-tooltip]');

        self::assertSame(['Abonnement', 'Anthropic'], $makers->each(static fn (Crawler $maker): string => trim($maker->text())));
        self::assertSame('via Abonnement', $makers->first()->attr('data-tooltip'));

        $this->browser->request('GET', '/ia/reglages/catalogue?fournisseur=Abonnement');
        self::assertCount(1, $this->browser->getCrawler()->filter('tbody tr'), 'le filtre par fournisseur le connaît');

        $this->browser->request('GET', '/ia/reglages');
        self::assertCount(1, $this->browser->getCrawler()->filter('select[name="roles[strong][model]"] optgroup[label="Abonnement"] option[value="haiku-by-plan"]'), 'le choix des modèles le range à part');
    }

    public function testTheSwitchOfAModelServedTwiceOnlyTouchesItsOwnLine(): void
    {
        $this->boot(synapse: ['platforms' => ['test.platform', 'app.platform.by-plan']], settings: self::sameModelTwice(), services: ['app.platform.by-plan' => ScriptedPlatform::class]);
        $this->browser->request('GET', '/ia/reglages/catalogue?q=claude-haiku-4-5');
        self::assertCount(1, $this->browser->getCrawler()->filter('tbody input[name="name"][value="haiku-by-plan"]'), 'la ligne dit quelle entrée elle vise');
        $post = fn (string $enable) => $this->browser->request('POST', '/ia/reglages/catalogue/bascule', ['_token' => $this->token(), 'id' => 'claude-haiku-4-5', 'name' => 'haiku-by-plan', 'enable' => $enable], [], ['HTTP_ACCEPT' => 'application/json']);

        $post('0');
        self::assertFalse(json_decode($this->content(), true)['active'] ?? null, 'sa ligne s\'éteint, même si l\'autre reste activée');
        $models = $this->store()->current()->document['models'] ?? [];
        self::assertArrayNotHasKey('haiku-by-plan', $models);
        self::assertArrayHasKey('claude-haiku-4-5', $models);

        $post('1');
        self::assertSame(422, $this->statusCode(), 'une entrée retirée ne revient pas d\'un clic : son prix et sa plateforme sont dans la version d\'avant');
        self::assertStringContainsString('Les versions', json_decode($this->content(), true)['message'] ?? '');
        self::assertSame($models, $this->store()->current()->document['models'] ?? []);
    }

    public function testAnEntryRemovedUnderItsOwnNameDoesNotComeBackAsAnother(): void
    {
        $settings = self::sameModelTwice('test.platform');
        unset($settings['models']['claude-haiku-4-5']);
        $this->boot(settings: $settings);
        $form = ['_token' => $this->token(), 'id' => 'claude-haiku-4-5', 'name' => 'haiku-by-plan'];
        $this->browser->request('POST', '/ia/reglages/catalogue/bascule', $form + ['enable' => '0'], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertFalse(json_decode($this->content(), true)['active'] ?? null);
        $models = $this->store()->current()->document['models'] ?? [];

        foreach (['application/json', 'text/html'] as $accept) {
            $this->browser->request('POST', '/ia/reglages/catalogue/bascule', $form + ['enable' => '1'], [], ['HTTP_ACCEPT' => $accept]);
            self::assertSame(422, $this->statusCode(), $accept);
            self::assertStringContainsString('Les versions', $this->content());
            self::assertSame($models, $this->store()->current()->document['models'] ?? [], 'rien ne revient sous un autre nom, par une autre plateforme');
        }
    }

    public function testAModelChosenByOneStageOfATaskCannotBeDeactivatedFromTheCatalogue(): void
    {
        $settings = self::sameModelTwice('test.platform');
        $settings['purposes']['chat']['stages']['quick'] = ['model' => 'haiku-by-plan'];
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class], settings: $settings);
        $this->browser->request('GET', '/ia/reglages/catalogue?q=haiku-by-plan');
        $switch = $this->browser->getCrawler()->filter('tbody input[type="checkbox"]');

        self::assertNotNull($switch->attr('disabled'));
        self::assertStringContainsString('Répondre dans la discussion (étape « Répondre vite »)', (string) $switch->closest('label')?->attr('data-tooltip'));
    }

    /**
     * @return array<string, mixed> les réglages d'essai, avec un même modèle servi par l'API puis par une autre plateforme
     */
    private static function sameModelTwice(string $platform = 'app.platform.by-plan'): array
    {
        $settings = SynapseTestKernel::settings();
        $haiku = ['model' => 'claude-haiku-4-5', 'family' => 'claude', 'region' => 'global', 'prices' => $settings['models']['scripted-light']['prices']];
        $settings['models']['claude-haiku-4-5'] = ['platform' => 'test.platform'] + $haiku;
        $settings['models']['haiku-by-plan'] = ['platform' => $platform] + $haiku;

        return $settings;
    }

    public function testAModelWithAnAnnouncedRetirementColoursItsRowAndMoreSoWhenActive(): void
    {
        $this->boot();
        $row = fn (): Crawler => (function (): Crawler {
            $this->browser->request('GET', '/ia/reglages/catalogue');

            return $this->browser->getCrawler()->filter('tbody tr:contains("claude-opus-4-5")');
        })();

        self::assertSame('soon', $row()->attr('data-retiring'), 'un retrait annoncé marque la ligne');
        self::assertStringStartsWith('Retrait annoncé le ', (string) $row()->filter('td[data-label="Modèle"] [data-tooltip]')->attr('data-tooltip'), 'la date est dans la bulle du nom');
        self::assertNull($row()->attr('data-active'));

        $this->browser->request('POST', '/ia/reglages/catalogue/bascule', ['_token' => $this->token(), 'id' => 'claude-opus-4-5', 'enable' => '1']);
        self::assertNotNull($row()->attr('data-active'), 'activé, la ligne le dit aussi, pour un ton plus voyant');
        self::assertNull($this->browser->getCrawler()->filter('tbody tr:contains("claude-opus-4-6")')->attr('data-retiring'), 'sans retrait annoncé, la ligne reste neutre');
    }

    public function testEachCatalogueModelTakesOneLineAndItsDetailsAreInATooltip(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages/catalogue');
        $row = $this->browser->getCrawler()->filter('tbody tr:contains("claude-haiku-4-5")');

        self::assertStringStartsWith('claude-haiku-4-5 · ', (string) $row->filter('td[data-label="Modèle"] [data-tooltip]')->attr('data-tooltip'), 'le nom technique passe dans la bulle');
        self::assertStringStartsWith('via ', (string) $row->filter('td[data-label="Fournisseur"] [data-tooltip]')->attr('data-tooltip'), 'la plateforme passe dans la bulle');
        self::assertCount(0, $row->filter('td[data-label="Modèle"] br, td[data-label="Fournisseur"] br'), 'une seule ligne visible');
    }

    public function testACatalogueSwitchSavesWithoutReloadingThePage(): void
    {
        $this->boot();
        $json = ['HTTP_ACCEPT' => 'application/json'];

        $this->browser->request('POST', '/ia/reglages/catalogue/bascule', ['_token' => $this->token(), 'id' => 'claude-haiku-4-5', 'enable' => '1'], [], $json);
        self::assertSame(200, $this->browser->getResponse()->getStatusCode());
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertTrue($answer['active'] ?? null, 'l\'état enregistré revient à l\'interrupteur');
        self::assertStringStartsWith('En vigueur : la version du ', $answer['version'] ?? '');
        self::assertArrayHasKey('claude-haiku-4-5', $this->store()->current()?->document['models'] ?? []);

        $this->browser->request('POST', '/ia/reglages/catalogue/bascule', ['_token' => $this->token(), 'id' => 'scripted-strong-5-5', 'enable' => '0'], [], $json);
        self::assertSame(422, $this->browser->getResponse()->getStatusCode());
        self::assertStringContainsString('ne peut pas être désactivé', json_decode((string) $this->browser->getResponse()->getContent(), true)['message'] ?? '');
    }

    public function testTheCatalogueIsFilteredAndSorted(): void
    {
        $this->boot();
        $names = fn (string $query): array => (function () use ($query): array {
            $this->browser->request('GET', '/ia/reglages/catalogue'.$query);

            return $this->browser->getCrawler()->filter('tbody tr td:first-child .synapse-catalog-hint')->each(static fn ($cell): string => trim($cell->text()));
        })();

        self::assertSame([], array_filter($names('?q=haiku'), static fn (string $name): bool => !str_contains(strtolower($name), 'haiku')), 'la recherche ne garde que les noms qui la contiennent');
        self::assertNotSame([], $names('?q=haiku'));

        $images = $names('?type=image');
        self::assertNotSame([], $images);
        self::assertSame([], array_filter($images, static fn (string $name): bool => !str_contains($name, 'Image') && !str_contains($name, 'Nano')), 'le type image ne garde que les modèles qui dessinent');

        $seeing = $names('?sait[]=image&sait[]=video');
        self::assertNotSame([], $seeing, 'on peut demander plusieurs compétences à la fois');
        self::assertNotContains('Claude Haiku 4.5', $seeing, 'seuls restent les modèles qui savent tout ce qui est coché');
        self::assertContains('Gemini 3.1 Pro (préversion)', $seeing);

        $this->browser->request('GET', '/ia/reglages/catalogue?sait[]=video');
        self::assertCount(1, $this->browser->getCrawler()->filter('a.synapse-pill[aria-pressed="true"]'), 'la compétence demandée est une pastille enfoncée');
        self::assertCount(6, $this->browser->getCrawler()->filter('a.synapse-pill[aria-pressed="false"]'));
        self::assertSame('/ia/reglages/catalogue', $this->browser->getCrawler()->filter('a.synapse-pill[aria-pressed="true"]')->attr('href'), 'un second clic sur la pastille l\'ôte');

        $roomiest = $names('?tri=contexte&sens=desc');
        self::assertStringContainsString('Gemini', $roomiest[0], 'le tri par fenêtre de lecture met les plus grandes en tête');

        $active = $names('?etat=active');
        self::assertNotContains('Claude Haiku 4.5', $active, 'seuls les modèles activés restent');

        $cheapFirst = $names('?type=text&tri=envoi&sens=asc');
        $dearFirst = $names('?type=text&tri=envoi&sens=desc');
        self::assertEqualsCanonicalizing($cheapFirst, $dearFirst, 'le tri ne change pas les lignes, seulement leur ordre');
        self::assertNotSame($cheapFirst[0], $dearFirst[0]);
    }

    public function testTheAdminGivesEachFeatureOneOfThreeSettingsOnTheirOwnTab(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages/fonctions');
        $options = $this->browser->getCrawler()->filter('select[name="features[web_search]"] option');

        self::assertSame(['Désactivée', 'Toujours activée', 'Au choix de chaque personne'], $options->each(static fn ($option): string => trim($option->text())));
        self::assertSame('on', $this->browser->getCrawler()->filter('select[name="features[web_search]"] option[selected]')->attr('value'), 'sans réglage, toujours activée');
        self::assertCount(0, $this->browser->getCrawler()->filter('select[name^="protections"], select[name^="tools"]'), 'les protections et les outils ont leur propre partie');

        $this->browser->request('POST', '/ia/reglages/fonctions', [
            '_token' => $this->token(),
            'features' => ['web_search' => 'choice', 'openings' => 'off', 'inconnue' => 'off'],
        ]);

        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages/fonctions?enregistre=1'));
        $settings = $this->store()->current()?->settings();
        self::assertSame(FeatureMode::Choice, $settings?->featureMode(Feature::WebSearch));
        self::assertSame(FeatureMode::Off, $settings->featureMode(Feature::Openings));

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'features' => ['web_search' => 'parfois']]);
        self::assertSame(422, $this->browser->getResponse()->getStatusCode(), 'une valeur hors des trois est refusée');
    }

    public function testTheAdminSwitchesEachProtectionOffOrOnReadingWhatItProtectsAndWhatIsRisked(): void
    {
        $this->boot(synapse: ['protections' => [
            'search_after_mail' => ['label' => 'Recherche après un mail', 'description' => 'Plus de recherche après un mail. Coupée, ce que dit le mail peut partir.'],
            'late_calls' => ['label' => 'Pas d\'appel tardif', 'description' => 'Tout ce qu\'il y a à en savoir.', 'guards' => 'Aucun appel après 21 h.', 'risk' => 'Le téléphone peut sonner la nuit.'],
        ]]);
        $page = '/ia/reglages/fonctions?partie=protections';
        $this->browser->request('GET', $page);
        $section = $this->browser->getCrawler()->filter('[data-slot="protections"]');

        self::assertSame(['protections[private_search]', 'protections[outside_approval]', 'protections[contacts]', 'protections[safeguards]', 'protections[search_after_mail]', 'protections[late_calls]'], $section->filter('select')->each(static fn ($select): string => (string) $select->attr('name')));
        self::assertSame(['Active', 'Coupée'], $section->filter('select')->first()->filter('option')->each(static fn ($option): string => trim($option->text())));
        self::assertSame(array_fill(0, 6, 'on'), $section->filter('option[selected]')->each(static fn ($option): string => (string) $option->attr('value')), 'toutes actives sans réglage');
        self::assertSame('Actives (6)', $section->filter('h2')->text());
        self::assertSame(Protection::Contacts->guards(), $section->filter('#synapse-protection-contacts-hint')->text(), 'active, elle dit en une phrase ce qu\'elle fait');
        self::assertSame('Plus de recherche après un mail.', $section->filter('#synapse-protection-search_after_mail-hint')->text(), 'sans phrase courte, celle de l\'application a la première de sa description');
        self::assertStringContainsString(Protection::Contacts->description(), $section->filter('details')->eq(2)->text(), 'le détail reste, replié');
        self::assertStringContainsString('Ne se coupent jamais', $section->text());

        $this->browser->request('POST', $page, [
            '_token' => $this->token(),
            'protections' => ['contacts' => 'off', 'late_calls' => 'off', 'safeguards' => 'on', 'inconnue' => 'off'],
        ]);

        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages/fonctions?enregistre=1&partie=protections'), 'on revient sur la partie qu\'on réglait');
        self::assertSame(['contacts' => 'off', 'late_calls' => 'off'], $this->store()->current()?->document['protections'] ?? null);

        $this->browser->request('GET', $page);
        $section = $this->browser->getCrawler()->filter('[data-slot="protections"]');
        self::assertSame(['Coupées (2)', 'Actives (4)'], $section->filter('h2')->each(static fn ($title): string => $title->text()), 'ce qui est coupé se voit d\'abord');
        self::assertSame([Protection::Contacts->risk(), 'Le téléphone peut sonner la nuit.'], $section->filter('[data-state="off"] .synapse-risk')->each(static fn ($risk): string => $risk->text()), 'coupée, elle dit ce que l\'on risque');

        $this->browser->request('POST', $page, ['_token' => $this->token(), 'protections' => ['contacts' => 'parfois']]);
        self::assertSame(422, $this->statusCode(), 'une valeur hors des deux est refusée');
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-slot="protections"]'), 'la page refusée montre la même partie');
    }

    public function testAPageLeftOpenNeverCutsAgainAProtectionSwitchedBackOnElsewhere(): void
    {
        $this->boot();
        $this->editor()->save(['protections' => ['contacts' => 'off']] + SynapseTestKernel::settings(), 'compte-7');
        $this->browser->request('GET', '/ia/reglages/fonctions?partie=protections');
        $open = $this->browser->getCrawler()->filter('[data-slot="protections"]')->closest('form')?->form();
        self::assertNotNull($open);
        $this->editor()->save(SynapseTestKernel::settings(), 'compte-8');

        $values = $open->getPhpValues();
        $values['protections'] = ['safeguards' => 'off'] + (\is_array($values['protections'] ?? null) ? $values['protections'] : []);
        self::assertSame('off', $values['protections']['contacts'] ?? null, 'la page montre encore l\'ancien réglage');
        $this->browser->request('POST', '/ia/reglages/fonctions?partie=protections', $values);

        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages/fonctions?enregistre=1&partie=protections'));
        self::assertSame(['safeguards' => 'off'], $this->store()->current()?->document['protections'] ?? null, 'seul ce qui a changé sur la page s\'enregistre');

        $values['protections']['outside_approval'] = 'parfois';
        $this->browser->request('POST', '/ia/reglages/fonctions?partie=protections', $values);
        self::assertSame(422, $this->statusCode());
        self::assertSame('on', $this->browser->getCrawler()->filter('#synapse-protection-contacts option[selected]')->attr('value'), 'la page refusée montre le réglage en vigueur');
        self::assertSame('on', $this->browser->getCrawler()->filter('input[name="protections_shown[contacts]"]')->attr('value'));
    }

    public function testTheOldAddressOfTheToolsShowsTheSamePageAsTheOptionsAndEachToolAppearsOnce(): void
    {
        $this->boot();
        $names = [];

        foreach (['/ia/outils', '/ia/reglages/fonctions?partie=outils'] as $page) {
            $this->browser->request('GET', $page);
            $crawler = $this->browser->getCrawler();
            self::assertSame('Outils et options', trim($crawler->filter('.synapse-tabs [aria-current="page"]')->text()), $page);
            self::assertStringStartsWith('Outils', trim($crawler->filter('.synapse-views [aria-current="true"]')->text()), $page);
            self::assertSame('/ia/reglages/fonctions?partie=outils', $crawler->filter('form[method="post"]')->attr('action'), $page.' enregistre au même endroit');
            $names[] = $crawler->filter('[data-tool]')->each(static fn ($row): string => (string) $row->attr('data-tool'));
        }

        self::assertSame($names[0], $names[1]);
        self::assertSame(array_unique($names[0]), $names[0], 'un outil ne se montre qu\'une fois, son réglage et son détail sur sa ligne');
        self::assertContains('look_up', $names[0]);
    }

    public function testTheToolsAreShownUnderTheGroupsTheApplicationNames(): void
    {
        $this->boot(synapse: ['tool_groups' => ['Fiches' => ['look_up', 'absent'], 'Vide' => ['absent']]]);
        $this->browser->request('GET', '/ia/outils');
        $sections = $this->browser->getCrawler()->filter('section.synapse-choices');
        $titles = $sections->filter('h2')->each(static fn ($title): string => $title->text());

        self::assertSame(['Fiches', 'Autres outils'], $titles, 'un groupe sans outil ne se montre pas');
        self::assertSame(['look_up'], $sections->first()->filter('[data-tool]')->each(static fn ($row): string => (string) $row->attr('data-tool')));
    }

    public function testAGroupNamedLikeTheRemainingToolsLosesNone(): void
    {
        $this->boot(synapse: ['tool_groups' => ['Autres outils' => ['look_up']]]);
        $this->browser->request('GET', '/ia/outils');
        $shown = $this->browser->getCrawler()->filter('section.synapse-choices [data-tool]')->each(static fn ($row): string => (string) $row->attr('data-tool'));

        self::assertContains('look_up', $shown);
        self::assertContains('delete_note', $shown);
    }

    public function testTheAdminSwitchesOffAToolOnTheFeaturesTabAndTheToolsPageSaysSo(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages/fonctions?partie=outils');
        $select = $this->browser->getCrawler()->filter('select[name="tools[look_up]"]');

        self::assertCount(1, $select, 'un outil qu\'aucune option ne commande a son propre réglage');
        self::assertSame(['Proposé', 'Désactivé'], $select->filter('option')->each(static fn ($option): string => trim($option->text())));
        self::assertSame('on', $select->filter('option[selected]')->attr('value'), 'sans réglage, proposé');
        self::assertStringContainsString('Cherche une fiche par son nom.', implode(' ', $this->browser->getCrawler()->filter('dialog')->each(static fn ($dialog): string => $dialog->text())), 'chaque outil a son détail en fenêtre, sur la même ligne que son réglage');

        $this->browser->request('POST', '/ia/reglages/fonctions?partie=outils', ['_token' => $this->token(), 'tools' => ['look_up' => 'off', 'inconnue' => 'off']]);

        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages/fonctions?enregistre=1&partie=outils'));
        $settings = $this->store()->current()?->settings();
        self::assertFalse($settings?->toolOn('look_up'));
        self::assertTrue($settings->toolOn('inconnue'), 'un nom qui n\'est celui d\'aucun outil est ignoré');

        $this->browser->request('GET', '/ia/outils');
        self::assertSame('off', $this->browser->getCrawler()->filter('[data-tool="look_up"] select option[selected]')->attr('value'));
        self::assertStringContainsString('désactivé</', $this->content(), 'son détail le dit aussi');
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

    public function testAModelOfTheCatalogueWrittenInTheDocumentWithoutItsPricesShowsThemOnceSaved(): void
    {
        $this->boot();
        $document = SynapseTestKernel::settings();
        $document['models']['claude-opus-5'] = ['platform' => 'test.platform', 'region' => 'global'];
        $document['models']['gemini-4-hydrogen'] = ['platform' => 'test.platform', 'region' => 'eu'];
        $post = fn (array $document) => $this->browser->request('POST', '/ia/reglages/document', ['_token' => $this->token(), 'document' => json_encode($document, \JSON_THROW_ON_ERROR)]);

        $post($document);
        self::assertSame(422, $this->statusCode());
        self::assertStringContainsString('depuis la région « global » seulement', $this->content());

        unset($document['models']['gemini-4-hydrogen']);
        $post($document);
        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages?enregistre=1'));

        $this->browser->request('GET', '/ia/reglages/document');
        self::assertStringContainsString('peuvent s\'omettre', $this->browser->getCrawler()->text());
        $shown = json_decode($this->browser->getCrawler()->filter('#synapse-document')->text(null, false), true, 64, \JSON_THROW_ON_ERROR);
        self::assertSame(['claude', 25], [$shown['models']['claude-opus-5']['family'], (int) $shown['models']['claude-opus-5']['prices'][0]['output']]);

        $this->browser->request('GET', '/ia/reglages/catalogue?q=claude-opus-5');
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('Claude Opus 5', $this->content());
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

        foreach (['/ia/reglages', '/ia/reglages/document', '/ia/reglages/essai', '/ia/taches/'.Uuid::v7()->toRfc4122().'/arret'] as $page) {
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

        self::assertStringContainsString('Un échange effacé : le journal des appels reste.', $this->content());
        self::assertNull($this->service('test.call_traces', CallTraces::class)->get($call->id));
        self::assertCount(1, $this->log()->search(new CallQuery(), 10, 0), 'le journal garde l\'appel');
    }

    public function testATraceTooOldIsNeitherShownNorKeptEvenWhenNoOtherCallPasses(): void
    {
        $this->boot();
        $call = $this->record('chat', 'scripted-light', Outcome::Answered, 1000);
        $traces = $this->service('test.call_traces', CallTraces::class);
        $traces->record(new CallTrace($call->id, new \DateTimeImmutable('-400 days'), 'Consigne ancienne', [], [], null, [], null, null, null));

        $this->browser->request('GET', '/ia/appels/'.$call->id);
        self::assertStringNotContainsString('Consigne ancienne', $this->content());

        $tester = new CommandTester(new PurgeTracesCommand($traces, new NativeClock(), 7));
        $tester->execute([]);
        self::assertStringContainsString('1 trace(s)', $tester->getDisplay());
        self::assertNull($traces->get($call->id));
    }

    public function testATraceShowsWhatEachToolReturnedForThisCallAndNotAnEarlierOneOfTheSameName(): void
    {
        $this->boot();
        $asking = $this->record('chat', 'scripted-light', Outcome::Answered, 1000, run: 'reponse-2');
        $answering = $this->record('chat', 'scripted-light', Outcome::Answered, 1000, run: 'reponse-2');
        $traces = $this->service('test.call_traces', CallTraces::class);
        $traces->record(new CallTrace($asking->id, new \DateTimeImmutable(), null, [], [], null, [['name' => 'look_up', 'arguments' => '{"name": "Paul"}']], 'tool_use', null, null));
        $traces->record(new CallTrace($answering->id, new \DateTimeImmutable(), null, [
            ['role' => 'user', 'text' => 'Et Anne ?', 'files' => 0, 'tool' => null],
            ['role' => 'tool', 'text' => 'Fiche de Anne', 'files' => 0, 'tool' => 'look_up'],
            ['role' => 'assistant', 'text' => 'Anne est là.', 'files' => 0, 'tool' => null],
            ['role' => 'user', 'text' => 'Et Paul ?', 'files' => 0, 'tool' => null],
            ['role' => 'tool', 'text' => 'Fiche de Paul', 'files' => 0, 'tool' => 'look_up'],
        ], [], 'Paul est là.', [], 'end_turn', null, null));

        $this->browser->request('GET', '/ia/appels/'.$asking->id, ['vue' => 'outils']);

        self::assertStringContainsString('Fiche de Paul', $this->content());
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
        foreach (['Par modèle', 'Par partie de l&#039;application', 'Par tâche', 'Une seule personne sur la période : anne', 'Pourquoi des appels n\'ont pas abouti', 'learning · atelier', 'quota'] as $expected) {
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

        self::assertStringContainsString('dont 60 % du texte envoyé déjà gardé en mémoire par le modèle, à prix réduit', $this->content(), '300 tokens relus sur 500 envoyés en tout');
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
        self::assertStringContainsString('Effet inconnu', $content, 'un outil qui ne dit rien de son effet n\'est pas présenté comme destructeur');
        self::assertStringContainsString('après confirmation', $content);
        self::assertStringContainsString('à revoir', $this->browser->getCrawler()->filter('.synapse-views [aria-current="true"]')->text(), 'le nom de la partie dit combien sont à revoir');
        $lines = $this->browser->getCrawler()->filter('[data-tool] .synapse-setting-text')->each(static fn ($line): string => $line->text());
        $reviewed = array_map(static fn (string $line): bool => str_contains($line, 'à revoir'), $lines);
        $first = $reviewed;
        rsort($first);
        self::assertContains(true, $reviewed);
        self::assertSame($first, $reviewed, 'les outils à revoir passent en tête');
    }

    public function testTheToolsPageNeitherShowsNorBlamesAParameterTheContextFills(): void
    {
        $this->boot(synapse: ['common_tools' => ['schedule_task']]);

        $this->browser->request('GET', '/ia/outils');

        $row = $this->browser->getCrawler()->filter('[data-tool="schedule_task"]');
        self::assertCount(1, $row);
        self::assertStringNotContainsString('à revoir', $row->text(), 'le modèle ne voit pas le compte, le sujet ni le fil : rien à lui expliquer');
        self::assertStringContainsString('quelques mots qui disent de quoi il s\'agit', $row->text(), 'ce que le modèle remplit reste montré');
        self::assertStringNotContainsString('conversation', $row->filter('table')->text());
    }

    public function testAToolServedOnlyToTheMcpServerIsShownAsReservedToConnectedServices(): void
    {
        $this->boot(services: ['app.mcp_tools' => OwnMcpToolbox::class]);

        $this->browser->request('GET', '/ia/outils');

        $crawler = $this->browser->getCrawler();
        $row = static fn (string $name) => $crawler->filter('[data-tool="'.$name.'"]');
        self::assertCount(1, $row('undeclared'));
        self::assertStringContainsString('réservé aux services reliés', $row('undeclared')->closest('details')?->filter('summary')->text() ?? '', 'il se range à part, replié');
        self::assertCount(0, $row('undeclared')->filter('select'), 'il ne se règle pas ici');
        self::assertStringContainsString('décidée par le serveur MCP de l\'application', $row('undeclared')->text(), 'ses droits ne sont pas ceux de l\'assistant');
        self::assertCount(1, $row('look_up'), 'un outil que l\'assistant a déjà ne se montre qu\'une fois');
        self::assertNull($row('look_up')->closest('details'));

        $offered = array_map(static fn ($tool): string => $tool->getName(), $this->service('test.toolbox', ToolboxInterface::class)->getTools());
        self::assertNotContains('undeclared', $offered, 'se montrer n\'offre rien à l\'assistant');
    }

    public function testTheToolsPageShowsWhereEachToolIsOfferedWhenTheApplicationPlacesThem(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/outils');
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-tool] [data-slot="places"]'), 'sans placement, rien n\'est dit');

        $this->kernel->shutdown();
        $this->boot(synapse: ['tool_places' => ['look_up' => ['assistant', 'mcp'], 'delete_note' => ['assistant']]]);
        $this->browser->request('GET', '/ia/outils');

        $places = fn (string $tool): string => trim($this->browser->getCrawler()->filter('[data-tool="'.$tool.'"] [data-slot="places"]')->text());
        self::assertSame('assistant, serveur MCP', $places('look_up'));
        self::assertSame('assistant', $places('delete_note'));
    }

    public function testTheCallsTabListsTheLatestMcpCallsAndTheirOutcomeInAViewOfItsOwn(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/appels');
        self::assertStringNotContainsString('Services reliés', $this->content(), 'sans appel, pas de vue de plus');

        $this->service('test.mcp_calls', McpCalls::class)->add(new McpCall('01a2889f-6a6f-7838-935d-722c4c55f800', new \DateTimeImmutable('2026-12-18 09:30'), 'look_up', 'claire@example.test', ['name'], 42, McpCall::REFUSED));
        $this->browser->request('GET', '/ia/appels');
        $this->browser->click($this->browser->getCrawler()->selectLink('Services reliés')->link());

        self::assertSame('Appels', trim($this->browser->getCrawler()->filter('.synapse-tabs [aria-current="page"]')->text()));
        self::assertSame('Services reliés', trim($this->browser->getCrawler()->filter('.synapse-views [aria-current="true"]')->text()));
        $row = $this->browser->getCrawler()->filter('table')->last()->filter('tbody tr');
        self::assertCount(1, $row);
        self::assertSame(['18/12/2026 09:30', 'look_up', 'claire@example.test', 'name', '42 ms', 'refusé : droit manquant'], $row->filter('td')->each(static fn ($cell): string => trim($cell->text())));
    }

    public function testACallTheAssistantMadeToARemoteServerIsListedWithItsServerAndDoesNotBrakeThePersonOnTheApplicationsServer(): void
    {
        $this->boot();
        $calls = $this->service('test.mcp_calls', McpCalls::class);
        $calls->add(new McpCall('01a2889f-6a6f-7838-935d-722c4c55f801', new \DateTimeImmutable('-10 seconds'), 'read_month', 'claire@example.test', ['month'], 120, McpCall::DONE, 'budget'));
        $calls->add(new McpCall('01a2889f-6a6f-7838-935d-722c4c55f802', new \DateTimeImmutable('-5 seconds'), 'look_up', 'claire@example.test', ['name'], 42, McpCall::DONE));

        self::assertSame(1, $calls->countSince('claire@example.test', new \DateTimeImmutable('-1 minute')), 'seuls les appels reçus freinent');
        self::assertSame(['budget', null], array_map(static fn (McpCall $call): ?string => $call->server, array_reverse($calls->latest())));

        $this->browser->request('GET', '/ia/appels?vue=mcp');
        self::assertStringContainsString('vers budget read_month', preg_replace('/\s+/', ' ', $this->browser->getCrawler()->filter('table')->last()->text()) ?? '');
    }

    public function testWithoutDeclaredTasksTheTasksTabSaysSoSimply(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app_note_new');

        $this->browser->request('GET', '/ia/taches');

        self::assertSame(200, $this->statusCode());
        self::assertSame('Tâches', trim($this->browser->getCrawler()->filter('[aria-current="page"]')->text()));
        self::assertStringContainsString('L\'application ne déclare pas encore ses tâches', $this->content());
        self::assertSame(['sorting', 'chat', 'research'], $this->browser->getCrawler()->filter('[data-task]')->each(static fn ($row): string => (string) $row->attr('data-task')), 'ses usages de l\'IA se lisent quand même');
        self::assertStringNotContainsString('non déclaré', $this->content(), 'rien n\'est un écart tant que rien n\'est déclaré');
        self::assertStringNotContainsString('entre le code et le journal', $this->content());
        self::assertStringContainsString('L\'assistant ne programme rien dans cette application.', $this->content());
    }

    public function testTheTasksTabShowsWhatLaunchesEachTaskItsNextPassItsTurnsItsModelAndWhatItDid(): void
    {
        $this->boot(tasks: true);
        $this->editor()->save(['purposes' => ['sorting' => ['model' => 'scripted-strong']]] + SynapseTestKernel::settings(), 'compte-7');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 250_000);

        $this->browser->request('GET', '/ia/taches');

        self::assertSame(200, $this->statusCode());
        $rows = $this->browser->getCrawler()->filter('[data-task]');
        self::assertSame(['sorting', 'chat', 'research'], $rows->each(static fn ($row): string => (string) $row->attr('data-task')), 'les tâches déclarées, puis l\'usage qu\'aucune ne déclare');
        $sorting = $rows->eq(0)->text();
        foreach (['Tri des notes', 'Range chaque note qui arrive.', 'Horloge', 'Chaque jour à 0 h 05', 'app:notes:lire', '5 0 * * *', 'Un seul appel', 'modèle propre', 'scripted-strong', '0,25 USD', 'Range cette note dans un thème.'] as $expected) {
            self::assertStringContainsString($expected, $sorting);
        }
        self::assertMatchesRegularExpression(self::NEXT_NIGHT, $sorting);
        $chat = $rows->eq(1)->text();
        foreach (['Événement', 'App\\Message\\NoteWritten', 'Quand la personne écrit une note', 'Jusqu\'à 6 appels', 'niveau courant'] as $expected) {
            self::assertStringContainsString($expected, $chat);
        }
        self::assertStringContainsString('non déclarée', $rows->eq(2)->filter('summary')->text());
    }

    public function testEachTaskIsOneShortLineThatOpensOnItsDetail(): void
    {
        $this->boot(tasks: true);
        $this->editor()->save(['purposes' => ['sorting' => ['model' => 'scripted-strong']]] + SynapseTestKernel::settings(), 'compte-7');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 250_000);

        $this->browser->request('GET', '/ia/taches');

        $crawler = $this->browser->getCrawler();
        self::assertCount(0, $crawler->filter('table.synapse-tasks'), 'les tâches de l\'application ne sont plus un tableau');
        $tasks = $crawler->filter('details.app-accordion[data-task]');
        self::assertCount(3, $tasks, 'une ligne repliable par tâche');
        self::assertCount(0, $crawler->filter('details[data-task][open]'), 'chaque tâche s\'ouvre fermée');

        $line = static fn (string $task, string $slot): string => trim((string) preg_replace('/\s+/u', ' ', $crawler->filter('[data-task="'.$task.'"] > summary [data-slot="'.$slot.'"]')->text()));
        self::assertSame('Tri des notes', $line('sorting', 'title'));
        self::assertSame('chaque jour à 0 h 05', $line('sorting', 'when'), 'quand elle passe, en mots, sans le nom de la commande');
        self::assertSame('scripted-strong-5-5', $line('sorting', 'model'), 'un modèle absent du catalogue garde son nom');
        self::assertSame('1 appel, 0,25 USD', $line('sorting', 'count'));
        self::assertSame('quand la personne écrit une note', $line('chat', 'when'));
        self::assertSame('rien vu', $line('chat', 'count'));

        $summary = $crawler->filter('[data-task="sorting"] > summary')->text();
        foreach (['app:notes:lire', '5 0 * * *', 'prochain passage', 'Range chaque note qui arrive.', 'niveau', 'Ce qu\'elle envoie'] as $folded) {
            self::assertStringNotContainsString($folded, $summary, 'le détail reste dans le repli : '.$folded);
        }

        $detail = $crawler->filter('[data-task="sorting"] > [data-slot="detail"]')->text();
        foreach (['Range chaque note qui arrive.', 'Un seul appel', 'Horloge', 'app:notes:lire', '5 0 * * *', 'modèle propre', 'scripted-strong', '1 appel', '0,25 USD'] as $expected) {
            self::assertStringContainsString($expected, $detail);
        }
        self::assertMatchesRegularExpression(self::NEXT_NIGHT, $detail);
        self::assertCount(1, $crawler->filter('[data-task="sorting"] > [data-slot="detail"] [data-slot="sends"] details.app-accordion > summary:contains("Lire la consigne")'), 'la consigne se replie dans le détail');
        self::assertCount(1, $crawler->filter('[data-task="sorting"] > [data-slot="detail"] a[href*="usage=sorting"]'), 'ses appels s\'ouvrent depuis le repli');
    }

    public function testTheLineOfAStagedTaskNamesTheModelOfEachStageInOrderAndItsClockInFewWords(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class], tasks: StagedTestTasks::class);
        $this->editor()->save(['purposes' => ['note_care' => ['stages' => ['effort-2' => ['role' => 'strong']]]]] + SynapseTestKernel::settings(), 'compte-7');

        $this->browser->request('GET', '/ia/taches');

        $crawler = $this->browser->getCrawler();
        $line = static fn (string $task, string $slot): string => trim((string) preg_replace('/\s+/u', ' ', $crawler->filter('[data-task="'.$task.'"] > summary [data-slot="'.$slot.'"]')->text()));
        self::assertSame('scripted-light → scripted-strong-5-5', $line('note_care', 'model'), 'deux étages de suite au même modèle n\'en font qu\'un');
        self::assertSame('toutes les 5 min', $line('wake', 'when'));
        self::assertCount(0, $crawler->filter('[data-task="note_care"] > summary [data-stage]'), 'le détail des étages reste dans le repli');
        self::assertCount(3, $crawler->filter('[data-task="note_care"] > [data-slot="detail"] [data-stage]'));
    }

    public function testTheTasksTabShowsEachStageOfATaskWithItsLevelItsModelAndItsThinking(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class], tasks: StagedTestTasks::class);
        $this->editor()->save(['purposes' => ['note_care' => ['stages' => ['effort-2' => ['role' => 'strong']]]]] + SynapseTestKernel::settings(), 'compte-7');

        $this->browser->request('GET', '/ia/taches');

        $care = $this->browser->getCrawler()->filter('[data-task="note_care"] [data-stage]');
        self::assertSame(['effort-1', 'effort-2', 'effort-3'], $care->each(static fn ($stage): string => (string) $stage->attr('data-stage')));
        self::assertSame('Premier effort · niveau rapide · scripted-light · réflexion légère', trim((string) preg_replace('/\s+/u', ' ', $care->eq(0)->text())));
        self::assertSame('puis Deuxième effort · niveau puissant · scripted-strong-5-5 · réflexion légère', trim((string) preg_replace('/\s+/u', ' ', $care->eq(1)->text())), 'le niveau que les réglages lui donnent');
        self::assertStringContainsString('puis Troisième effort · niveau puissant', $care->eq(2)->text());
        self::assertCount(2, $this->browser->getCrawler()->filter('[data-task="chat"] [data-stage]'));
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-task="voice"] [data-stage]'), 'une tâche sans étage montre son seul modèle');
    }

    public function testTheSentenceOfATriggerKeepsItsCapitalsAndOnlyItsFirstLetterIsRaised(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class], tasks: StagedTestTasks::class);

        $this->browser->request('GET', '/ia/taches');

        $chat = $this->browser->getCrawler()->filter('[data-task="chat"] .synapse-trigger')->text();
        self::assertStringContainsString('Quand Nestor lit un PDF', $chat);
        self::assertStringContainsString('Quand la personne fait lire une réponse', $this->browser->getCrawler()->filter('[data-task="voice"] .synapse-trigger')->text());
    }

    public function testTheLevelsTabShowsEachStageOfATaskAndSetsItsLevelModelAndThinking(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class]);

        $this->browser->request('GET', '/ia/reglages');
        $crawler = $this->browser->getCrawler();
        self::assertStringContainsString('Répondre dans la discussion (avec les outils)', $crawler->filter('[data-choice="standard"] .synapse-choice-tasks')->text(), 'un étage qui suit un niveau se lit dessous');
        self::assertStringNotContainsString('premier effort', mb_strtolower($crawler->filter('[data-slot="levels"]')->text()), 'un étage servi comme sa tâche ne se répète pas');
        self::assertSame(['note_care/effort-2', 'note_care/effort-3'], $crawler->filter('[data-slot="apart"] .synapse-choice')->each(static fn ($row): string => (string) $row->attr('data-choice')), 'un étage à qui l\'application donne une autre réflexion s\'écarte de son niveau');
        $effort = $crawler->filter('[data-choice="note_care/effort-2"]');
        self::assertSame('Soigner une note qui traîne, étape « Deuxième effort »', $effort->filter('.synapse-choice-name > strong')->text());
        self::assertSame('Niveau prévu : courant. Seule la réflexion change.', trim($effort->filter('[data-slot="planned"]')->text()), 'ce que l\'application prévoit se lit sous son nom');
        self::assertSame('Comme prévu (courant)', trim($effort->filter('select[name="purposes[note_care][stages][effort-2][role]"] option')->first()->text()));
        self::assertCount(0, $effort->filter('button[name="release"]'), 'elle est comme l\'application la veut : rien à rendre');

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'purposes' => ['note_care' => ['model' => '', 'thinking' => '', 'stages' => [
            'effort-1' => ['role' => '', 'model' => '', 'thinking' => 'high'],
            'effort-2' => ['role' => 'strong', 'model' => '', 'thinking' => ''],
            'effort-3' => ['role' => '', 'model' => '', 'thinking' => ''],
        ]]]]);

        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages?enregistre=1'));
        $current = $this->store()->current();
        self::assertNotNull($current);
        self::assertSame(['effort-1', 'effort-2'], array_keys($current->document['purposes']['note_care']['stages'] ?? []), 'un étage laissé comme prévu ne s\'écrit pas');
        self::assertSame('high', $current->document['purposes']['note_care']['stages']['effort-1']['thinking']);
        self::assertSame(Role::Strong, $current->settings()->startingPresetOf(StagedTestPurpose::Care, 'effort-2'));

        $this->browser->request('POST', '/ia/reglages', ['_token' => $this->token(), 'purposes' => ['note_care' => ['model' => '', 'thinking' => '', 'stages' => [
            'effort-1' => ['role' => '', 'model' => '', 'thinking' => ''],
            'effort-2' => ['role' => '', 'model' => '', 'thinking' => ''],
        ]]]]);
        self::assertArrayNotHasKey('note_care', $this->store()->current()?->document['purposes'] ?? [], 'tout remis comme prévu, la tâche n\'a plus de réglage à part');
    }

    public function testWhatIsWorthKnowingAboutTheSettingsReadsUnderItsTitleNotBesideIt(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['models'][$settings['roles']['standard']['model']]['retires'] = new \DateTimeImmutable('+10 days')->format('Y-m-d');
        $this->boot(settings: $settings);

        $this->browser->request('GET', '/ia/reglages');
        $alert = $this->browser->getCrawler()->filter('.app-alert[data-tone="warning"]')->first();

        self::assertCount(1, $alert->children(), 'l\'encadré range ses enfants côte à côte : il n\'en a qu\'un');
        self::assertSame(['p', 'ul'], $alert->children()->first()->children()->each(static fn ($node): string => $node->nodeName()));
        self::assertStringContainsString('À savoir', $alert->text());
    }

    public function testNoAlertPutsItsSentencesSideBySide(): void
    {
        $alerts = 0;

        foreach (glob(\dirname(__DIR__, 2).'/templates/*/*.html.twig') ?: [] as $template) {
            $markup = (string) preg_replace(['/\{#.*?#\}/s', '/\{%.*?%\}/s', '/\{\{.*?\}\}/s'], ['', '', 'mot'], (string) file_get_contents($template));

            foreach (new Crawler($markup)->filter('.app-alert') as $alert) {
                ++$alerts;
                $parts = array_filter(iterator_to_array($alert->childNodes), static fn (\DOMNode $node): bool => '' !== trim((string) $node->textContent));
                self::assertCount(1, $parts, basename(\dirname($template)).'/'.basename($template).' : un encadré range ses enfants côte à côte, il n\'en a qu\'un');
            }
        }

        self::assertGreaterThan(10, $alerts);
        $this->boot();

        foreach (['chat', 'sorting'] as $purpose) {
            $this->record($purpose, 'scripted-light', Outcome::Failed, 0, error: 'UnsupportedCapability');
            $this->record($purpose, 'scripted-light', Outcome::Failed, 0, error: 'UnsupportedCapability');
            $this->record($purpose, 'scripted-light', Outcome::Failed, 0, error: 'UnsupportedCapability');
        }

        $this->browser->request('GET', '/ia/');
        $alert = $this->browser->getCrawler()->filter('.app-alert[data-tone="danger"]');
        self::assertCount(1, $alert->children());
        self::assertCount(2, $alert->filter('p'), 'une phrase par tâche en panne');

        $token = $this->token();
        $document = $this->store()->current()->document ?? [];
        $document['ceilings']['purposes']['inconnu'] = 1.0;
        $this->store()->add(new SettingsVersion('fautive', new \DateTimeImmutable('+1 second'), 'compte-7', null, $document));
        $this->browser->request('POST', '/ia/reglages/catalogue/bascule', ['_token' => $token, 'id' => 'claude-haiku-4-5', 'enable' => '1']);

        self::assertSame(422, $this->browser->getResponse()->getStatusCode());
        $alert = $this->browser->getCrawler()->filter('.app-alert[data-tone="danger"]');
        self::assertStringContainsString('Les réglages sont refusés', $alert->text());
        self::assertCount(1, $alert->children());
    }

    public function testTheWaitForAQuotaIsShownWithTheTaskAndSavingThePageKeepsWhatItDoesNotShow(): void
    {
        $this->boot();
        $settings = SynapseTestKernel::settings();
        $settings['purposes'] = ['chat' => ['quota_retry' => ['times' => 2]], 'sorting' => ['quota_retry' => ['times' => 1, 'seconds' => 10, 'longest' => 30]], 'research' => ['searches' => 3]];
        $this->editor()->save($settings, 'compte-7');

        $this->browser->request('GET', '/ia/reglages');
        $crawler = $this->browser->getCrawler();
        $said = $crawler->filter('[data-slot="extras"] li');

        self::assertCount(2, $said, 'seules les tâches qui ont quelque chose à elles y sont');
        self::assertStringContainsString('2 nouveaux essais après 1,5 s puis le double à chaque fois, 5 s d\'attente au plus (60 s sans personne devant l\'écran)', $said->eq(1)->text());
        self::assertStringContainsString('1 nouvel essai après 10 s, 30 s d\'attente au plus', $said->eq(0)->text());

        $this->browser->submit($crawler->filter('form.app-stack')->form());

        $purposes = $this->store()->current()?->document['purposes'] ?? [];
        self::assertSame(2, $purposes['chat']['quota_retry']['times'] ?? null);
        self::assertSame(3, $purposes['research']['searches'] ?? null);
    }

    public function testAVoiceOrEmbeddingTaskIsOfferedOnlyModelsOfItsKindAndSavingThePageKeepsItsModel(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class]);
        $price = ['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0];
        $settings = SynapseTestKernel::settings();
        $settings['models'] += [
            'gemini-3.8-flash-tts' => ['platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => [$price]],
            'gemini-embedding-2' => ['platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => [$price]],
            'claude-haiku-4-5' => ['platform' => 'test.platform', 'family' => 'claude', 'region' => 'global', 'prices' => [$price]],
        ];
        $settings['purposes'] = ['voice' => ['model' => 'gemini-3.8-flash-tts'], 'memory' => ['model' => 'gemini-embedding-2']];
        $this->editor()->save($settings, 'compte-7');

        $this->browser->request('GET', '/ia/reglages');
        $crawler = $this->browser->getCrawler();
        $offered = static fn (string $select): array => $crawler->filter('select[name="'.$select.'"] option')->each(static fn ($option): string => (string) $option->attr('value'));

        self::assertContains('gemini-3.8-flash-tts', $offered('purposes[voice][model]'));
        self::assertNotContains('claude-haiku-4-5', $offered('purposes[voice][model]'), 'une tâche de voix ne se voit proposer que des modèles de voix');
        self::assertNotContains('gemini-embedding-2', $offered('purposes[voice][model]'));
        self::assertContains('gemini-embedding-2', $offered('purposes[memory][model]'));
        self::assertNotContains('claude-haiku-4-5', $offered('purposes[memory][model]'), 'une tâche d\'empreintes ne se voit proposer que des modèles d\'empreintes');
        self::assertNotContains('gemini-embedding-2', $offered('roles[light][model]'), 'un niveau de texte ne propose pas un modèle d\'empreintes');
        self::assertNotContains('gemini-3.8-flash-tts', $offered('roles[light][model]'));

        $form = $crawler->filter('form.app-stack')->form();
        $this->browser->submit($form);

        $purposes = $this->store()->current()?->document['purposes'] ?? [];
        self::assertSame('gemini-3.8-flash-tts', $purposes['voice']['model'] ?? null, 'enregistrer la page n\'efface pas le modèle de la voix');
        self::assertSame('gemini-embedding-2', $purposes['memory']['model'] ?? null);
    }

    public function testTheEmbeddingLevelOffersOnlyEmbeddingModelsAndItsCallsAreShownInTheCallsSpendingAndTasksTabs(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['models']['empreintes'] = ['model' => 'gemini-embedding-2', 'platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 0.2, 'output' => 0.0]]];
        $settings['roles']['embedding'] = ['model' => 'empreintes'];
        $this->boot(synapse: ['purposes' => EmbeddingPurpose::class], tasks: EmbeddingTestTasks::class, settings: $settings);
        $this->log()->record(new CallRecord(Uuid::v7()->toRfc4122(), 'memory', Role::Embedding, 'gemini-embedding-2', 'global', new \DateTimeImmutable(), 300, Outcome::Answered, 2_500_000, 0, 0, 0, 0, 0, 500_000, Currency::Usd, 500_000, Currency::Usd, null, null, null, null));

        $this->browser->request('GET', '/ia/reglages');
        $crawler = $this->browser->getCrawler();
        $offered = $crawler->filter('select[name="roles[embedding][model]"] option')->each(static fn ($option): string => (string) $option->attr('value'));
        self::assertSame(['empreintes'], $offered, 'le niveau « empreintes » ne propose que des modèles d\'empreintes');
        self::assertNotContains('empreintes', $crawler->filter('select[name="roles[light][model]"] option')->each(static fn ($option): string => (string) $option->attr('value')));
        self::assertSame('Voix et recherche par le sens', $crawler->filter('[data-slot="others"] h2')->text());
        self::assertCount(0, $crawler->filter('select[name="roles[embedding][thinking]"]'), 'un modèle d\'empreintes ne réfléchit pas');

        $this->browser->request('GET', '/ia/appels');
        $row = $this->browser->getCrawler()->filter('tbody tr')->first()->text();
        self::assertStringContainsString('gemini-embedding-2', $row);
        self::assertStringContainsString('0,50', $row);

        $this->browser->request('GET', '/ia/depenses');
        self::assertStringContainsString('memory', $this->browser->getCrawler()->text());

        $this->browser->request('GET', '/ia/taches');
        $task = $this->browser->getCrawler()->filter('[data-task="memory"]')->text();
        self::assertStringContainsString('gemini-embedding-2', $task);
        self::assertStringContainsString('niveau empreintes', $task);
    }

    public function testTheCallLogSaysWhichStageOfItsTaskACallServed(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class]);
        $this->log()->record(new CallRecord(Uuid::v7()->toRfc4122(), 'note_care', Role::Strong, 'scripted-strong-5-5', 'global', new \DateTimeImmutable(), 800, Outcome::Answered, 100, 0, 0, 20, 0, 0, 500, Currency::Usd, 500, Currency::Usd, null, 'anne', null, null, 'effort-3'));

        $this->browser->request('GET', '/ia/appels');

        self::assertStringContainsString('Troisième effort', $this->browser->getCrawler()->filter('tbody')->last()->text());
    }

    public function testATaskPostedByTheAssistantShowsWhoPostedItAndStopsInOneGestureWithTheFormToken(): void
    {
        $this->boot(synapse: ['common_tools' => ['schedule_task']]);
        $tasks = $this->service('test.scheduled_tasks', ScheduledTasks::class);
        $id = Uuid::v7()->toRfc4122();
        $tasks->add(new ScheduledTask($id, 'anne', 'c-12', null, 'chat', 'Le colis', 'Regarder si le colis est arrivé.', 'P1D', new \DateTimeImmutable('+1 hour'), ScheduledTaskState::Active, new \DateTimeImmutable()));

        $this->browser->request('GET', '/ia/taches');
        $row = $this->browser->getCrawler()->filter('[data-posed-task]')->text();
        foreach (['Le colis', 'anne', 'conversation c-12', 'Chaque jour', 'En cours'] as $expected) {
            self::assertStringContainsString($expected, $row);
        }

        $this->browser->request('POST', '/ia/taches/'.$id.'/arret', ['_token' => 'faux']);
        self::assertSame(403, $this->statusCode());
        self::assertSame(ScheduledTaskState::Active, $tasks->find($id)?->state);

        $this->browser->request('GET', '/ia/taches');
        $form = $this->browser->getCrawler()->filter('[data-posed-task] form');
        $this->browser->request('POST', (string) $form->attr('action'), ['_token' => (string) $form->filter('input[name="_token"]')->attr('value')]);
        $this->browser->followRedirect();

        self::assertSame(ScheduledTaskState::Stopped, $tasks->find($id)->state);
        self::assertSame(AdminController::ANONYMOUS, $tasks->find($id)->stoppedBy);
        self::assertStringContainsString('C\'est arrêté', $this->content());
        self::assertStringContainsString('Arrêté', $this->browser->getCrawler()->filter('[data-posed-task]')->text());
    }

    public function testTheMapDrawsWhatLaunchesEachTaskFromTheCodeAndCountsWhatTheLogSaw(): void
    {
        $this->boot(tasks: true);
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 250_000, origin: 'app:notes:lire');
        $this->record('chat', 'scripted-strong', Outcome::Answered, 100_000, run: 'reponse-1', origin: 'App\\Message\\NoteWritten', offered: ['lire_la_note', 'chercher'], called: ['lire_la_note']);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 100_000, run: 'reponse-1', origin: 'App\\Message\\NoteWritten', offered: ['lire_la_note', 'chercher'], called: []);

        $this->browser->request('GET', '/ia/carte');

        self::assertSame(200, $this->statusCode());
        $crawler = $this->browser->getCrawler();
        self::assertSame('Tâches', trim($crawler->filter('[aria-current="page"]')->text()));
        self::assertSame('Carte', trim($crawler->filter('.synapse-views [aria-current="true"]')->text()), 'la carte est une vue de l\'onglet « Tâches »');
        self::assertCount(4, $crawler->filter('.synapse-map-node'), 'deux déclencheurs, deux tâches');
        self::assertCount(2, $crawler->filter('.synapse-map path[data-state="seen"]'));
        self::assertCount(0, $crawler->filter('.synapse-map path[data-state="undeclared"]'));
        self::assertSame(['2', '3', '0,45 USD', '0'], [$crawler->filter('[data-slot="passes"]')->text(), $crawler->filter('[data-slot="calls"]')->text(), $crawler->filter('[data-slot="spent"]')->text(), $crawler->filter('[data-slot="gaps"]')->text()]);
        $clock = $crawler->filter('[data-trigger]')->first()->text();
        foreach (['Horloge', 'app:notes:lire 5 0 * * *', 'Tri des notes', '1 appel, 0,25 USD'] as $expected) {
            self::assertStringContainsString($expected, $clock);
        }
        self::assertCount(0, $crawler->filter('[data-task]'), 'la fiche d\'une tâche n\'a qu\'une place, la liste');
        $node = $crawler->filter('a.synapse-map-node[data-side="task"]')->last();
        $this->browser->request('GET', (string) $node->attr('href'));
        $chat = $this->browser->getCrawler()->filter('[data-task="chat"]');
        self::assertSame($chat->attr('id'), $node->attr('data-node'), 'la carte ouvre la fiche de la liste');
        $chat = $chat->text();
        self::assertStringContainsString('1 passage, 2 appels, 0,20 USD', $chat, 'une réponse de deux appels est un passage');
        self::assertStringContainsString('Demandés : lire_la_note ×1', $chat);
        self::assertStringContainsString('Offerts, jamais demandés : chercher', $chat);
    }

    public function testTheMapListsAsGapsWhatServedWithoutTheCodeDescribingIt(): void
    {
        $this->boot(tasks: true);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, at: '-2 hours');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app_note_new', at: '-1 hour');
        $this->record('research', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app:recherche');
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000);
        $this->record('synapse:doctor', 'scripted-strong', Outcome::Answered, 10_000);

        $this->browser->request('GET', '/ia/carte');

        $crawler = $this->browser->getCrawler();
        $gaps = $crawler->filter('.synapse-map-gaps li')->each(static fn ($gap): string => $gap->text());
        self::assertCount(3, $gaps, 'l\'appel d\'avant que le journal ne note l\'origine n\'est pas un écart');
        self::assertStringContainsString('L\'usage « research » (research) a fait 1 appel', $gaps[0]);
        self::assertStringContainsString('« Tri des notes » a été lancée par « app_note_new » (1 appel', $gaps[1]);
        self::assertStringContainsString('1 appel sans origine', $gaps[2]);
        self::assertGreaterThanOrEqual(3, $crawler->filter('.synapse-map path[data-state="undeclared"]')->count());
        self::assertCount(2, $crawler->filter('.synapse-map path[data-state="idle"]'), 'les deux déclencheurs déclarés n\'ont rien lancé');
        self::assertStringContainsString('pour lui-même, l\'essai des modèles', $this->content());
    }

    public function testTheMapKnowsWhatTheBundleLaunchesItselfAndKeepsAsAGapWhatNobodyDeclares(): void
    {
        $this->boot(tasks: OwnTriggerTestTasks::class);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_api_send');
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse:tasks:run');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse:memory-search', parent: 'synapse_chat_send');

        $this->browser->request('GET', '/ia/carte');

        $crawler = $this->browser->getCrawler();
        self::assertSame('0', $crawler->filter('[data-slot="gaps"]')->text());
        self::assertCount(0, $crawler->filter('.synapse-map path[data-state="undeclared"]'));
        self::assertStringNotContainsString('on déclaré', $crawler->filter('body')->text());
        $rows = $crawler->filter('[data-trigger]')->each(static fn ($row): string => $row->text());
        self::assertCount(4, $rows, 'celui que l\'application déclare, et les trois autres du paquet qui ont servi, sans ceux qui n\'ont pas servi');
        self::assertStringContainsString('À l\'heure de ce qui est programmé Synapse synapse:tasks:run', $rows[0]);
        self::assertStringContainsString('Quand l\'appli envoie un message Synapse synapse_api_send', implode(' ', $rows));
        self::assertStringContainsString('À chaque recherche dans la mémoire Synapse synapse:memory-search', implode(' ', $rows));
        self::assertSame(['seen'], array_values(array_unique(array_filter($crawler->filter('[data-chain]')->each(static fn ($chain): string => (string) $chain->attr('data-chain')), static fn (string $state): bool => 'idle' !== $state))), 'la recherche que lance le passage d\'une tâche n\'est pas à déclarer');
        $this->browser->request('GET', '/ia/taches');
        self::assertStringContainsString('memory-search · 1 appel', $this->browser->getCrawler()->filter('[data-task="chat"]')->text());

        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app_note_new');
        $this->browser->request('GET', '/ia/carte');

        $gaps = $this->browser->getCrawler()->filter('.synapse-map-gaps li')->each(static fn ($gap): string => $gap->text());
        self::assertCount(1, $gaps, 'une page de l\'application qu\'elle ne déclare pas reste un écart');
        self::assertStringContainsString('« app_note_new »', $gaps[0]);
    }

    public function testTheSentenceOfTheApplicationReplacesTheOneOfTheBundleOnTheSameTrigger(): void
    {
        $this->boot(tasks: OwnTriggerTestTasks::class);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_chat_send');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_chat_send');

        $this->browser->request('GET', '/ia/carte');

        $crawler = $this->browser->getCrawler();
        self::assertCount(1, $crawler->filter('[data-trigger]'), 'un seul nœud pour les deux déclarations');
        $row = $crawler->filter('[data-trigger]')->text();
        self::assertStringContainsString('Quand Anne parle Synapse synapse_chat_send', $row);
        self::assertStringContainsString('2 appels', $row);
        self::assertStringNotContainsString('Quand la personne écrit à l\'assistant', $row);
    }

    public function testATaskThatLeavesFromAPageOfTheBundleWithoutDeclaringItIsAGapUnlessItAnswersThere(): void
    {
        $this->boot(tasks: OwnTriggerTestTasks::class);

        foreach (['synapse_chat_send', 'synapse_api_decide', 'synapse:tasks:run'] as $origin) {
            $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: $origin);
        }

        foreach (['synapse:memory-search', 'synapse:bench'] as $origin) {
            $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: $origin);
        }

        self::assertSame([], $this->gapsOfTheMap(), 'une page déclarée vaut pour toutes les réponses, et le paquet est seul à appeler l\'IA dans sa recherche et son banc d\'essai');
        self::assertStringContainsString('le code décrit tout ce qui a servi', $this->content());

        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_chat_send');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse:tasks:run');
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse:wake');

        $found = $this->gapsOfTheMap();
        self::assertCount(3, $found);

        foreach (['synapse_chat_send', 'synapse:tasks:run', 'synapse:wake'] as $origin) {
            self::assertStringContainsString('par « '.$origin.' » (1 appel', implode(' ', $found));
        }

        self::assertStringNotContainsString('le code décrit tout ce qui a servi', $this->content());
        self::assertCount(3, $this->browser->getCrawler()->filter('.synapse-map path[data-state="undeclared"]'));
        self::assertCount(0, $this->browser->getCrawler()->filter('.synapse-map-node[data-state="undeclared"]'), 'le déclencheur, lui, reste celui de Synapse');
    }

    public function testTheCardOfATaskSaysWhatLaunchedItWithoutBeingDeclaredEvenAPageOfTheBundle(): void
    {
        $this->boot(tasks: OwnTriggerTestTasks::class);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_api_decide');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_chat_send');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app_note_new');

        $this->browser->request('GET', '/ia/taches');

        $launches = fn (string $task): string => implode(' ', $this->browser->getCrawler()->filter('[data-task="'.$task.'"] .synapse-trigger')->each(static fn ($row): string => $row->text()));
        self::assertStringNotContainsString('non déclaré', $launches('chat'), 'une page déclarée vaut pour toutes les réponses');
        self::assertStringContainsString('synapse_chat_send non déclaré', $launches('sorting'));
        self::assertStringContainsString('app_note_new Une page non déclaré', $launches('sorting'));
        self::assertStringContainsString('2 écarts entre le code et le journal', $this->content());
    }

    public function testTheMapCountsEachCallOnceWhenItReadsTheLogInSeveralGoes(): void
    {
        $this->boot(tasks: true);

        for ($index = 0; $index <= MapScreen::BATCH; ++$index) {
            $this->record('chat', 'scripted-strong', Outcome::Answered, 1000, run: 'reponse-'.$index, origin: 'app_note_new');
        }

        $this->browser->request('GET', '/ia/carte');

        self::assertSame((string) (MapScreen::BATCH + 1), trim($this->browser->getCrawler()->filter('[data-slot="passes"]')->text()), 'chaque réponse est lue, aucune deux fois');
        self::assertStringContainsString((MapScreen::BATCH + 1).' appels', $this->browser->getCrawler()->filter('[data-trigger]')->last()->text());
    }

    public function testTheLastDayIsReadWholeWhenTheTasksLiveInAnotherTimeZoneThanTheClock(): void
    {
        foreach (['Asia/Tokyo', 'America/Los_Angeles'] as $zone) {
            $this->boot(synapse: ['tasks' => ['timezone' => $zone]], tasks: true);
            $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app_note_new', at: '-23 hours');
            $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app_note_new', at: '-30 hours');

            $this->browser->request('GET', '/ia/taches', ['periode' => '24h']);

            self::assertStringStartsWith('1 appel,', trim($this->browser->getCrawler()->filter('[data-task="chat"] > summary [data-slot="count"]')->text()), $zone);
        }
    }

    public function testAnAnswerCountsForTheTaskThatAnswersEvenWhenAWakeOfTheSamePurposeIsDeclaredFirst(): void
    {
        $this->boot(tasks: WakeBeforeAnswerTestTasks::class);

        foreach (['synapse_api_send', 'synapse_chat_retry', 'synapse:tasks:run'] as $origin) {
            $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: $origin);
        }

        self::assertSame([], $this->gapsOfTheMap());
        $this->browser->request('GET', '/ia/taches');
        $count = fn (string $task): string => trim($this->browser->getCrawler()->filter('[data-task="'.$task.'"] > summary [data-slot="count"]')->text());
        self::assertSame('rien vu', $count('reveil'));
        self::assertStringContainsString('3 appels', $count('discussion'));
    }

    public function testWhatTheBundleServesByItselfDuringAnAnswerIsNeverAGap(): void
    {
        $this->boot(synapse: ['summary_purpose' => 'sorting'], tasks: OwnTriggerTestTasks::class);
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_chat_send');
        $this->browser->request('GET', '/ia/carte');
        self::assertSame('0', $this->browser->getCrawler()->filter('[data-slot="gaps"]')->text(), 'le paquet résume les fils sous cet usage');

        $this->boot(synapse: ['title_purpose' => 'sorting'], tasks: OwnTriggerTestTasks::class);
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_chat_send');
        $this->browser->request('GET', '/ia/carte');
        self::assertSame('0', $this->browser->getCrawler()->filter('[data-slot="gaps"]')->text(), 'ni quand il écrit leur titre');

        $this->boot(synapse: ['tasks' => ['purpose' => 'sorting']], tasks: OwnTriggerTestTasks::class);
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse:tasks:run');
        $this->browser->request('GET', '/ia/carte');
        self::assertSame('0', $this->browser->getCrawler()->filter('[data-slot="gaps"]')->text(), 'ce que l\'assistant programme passe sous cet usage');

        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_chat_send');
        $this->browser->request('GET', '/ia/carte');
        self::assertSame('1', $this->browser->getCrawler()->filter('[data-slot="gaps"]')->text(), 'mais pas dans la discussion');
    }

    public function testAnUndeclaredCaseOfATriggerOfTheBundleIsShownAndIsAGap(): void
    {
        $this->boot(tasks: OwnTriggerCaseTestTasks::class);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_chat_send', case: 'tape');

        $this->browser->request('GET', '/ia/carte');
        self::assertSame('0', $this->browser->getCrawler()->filter('[data-slot="gaps"]')->text());

        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'synapse_chat_send', case: 'dicte');
        $this->browser->request('GET', '/ia/carte');

        $crawler = $this->browser->getCrawler();
        self::assertCount(2, $crawler->filter('[data-trigger]'));
        self::assertStringContainsString('synapse_chat_send · dicte', $crawler->filter('[data-trigger]')->last()->text());
        self::assertStringContainsString('« synapse_chat_send · dicte »', $crawler->filter('.synapse-map-gaps li')->text());
    }

    public function testTheMapSaysWhatEachTaskReadsWhoReadsWhatAndWhatLeavesUnnamed(): void
    {
        $this->boot(tasks: true);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'App\\Message\\NoteWritten', at: '-3 hours');
        $notes = new BriefPiece('Les notes', 3_000, 12);
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app:notes:lire', at: '-2 hours', brief: new BriefReading([new BriefPiece('Consigne du tri', 1_000), $notes], 4_000, 100));
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app:notes:lire', at: '-1 hour', brief: new BriefReading([new BriefPiece('Consigne du tri', 1_000)], 1_000, 0));
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'App\\Message\\NoteWritten', brief: new BriefReading([$notes, new BriefPiece(BriefReader::ANSWERS, 500, 2)], 3_500, 1_500));
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'App\\Message\\NoteWritten');

        $this->browser->request('GET', '/ia/taches');

        $crawler = $this->browser->getCrawler();
        $sorting = $crawler->filter('[data-task="sorting"]')->text();
        foreach (['Ce qu\'elle envoie au modèle', 'Consigne du tri', "1\u{202F}000 signes", 'Les notes', "3\u{202F}000 signes · 12 éléments · dans 1 appel sur 2", 'Texte sans nom', '50 signes · 2 %'] as $expected) {
            self::assertStringContainsString($expected, $sorting);
        }
        self::assertStringNotContainsString('à nommer', $sorting, 'un peu de texte entre deux morceaux ne se signale pas');
        $chat = $crawler->filter('[data-task="chat"]')->text();
        self::assertStringContainsString('Ses réponses d\'avant', $chat, 'le nom que Synapse pose se lit sans son début');
        self::assertStringContainsString('à nommer', $chat);
        self::assertStringContainsString('1 appel sans rien de nommé', $chat, 'l\'appel d\'avant que le journal ne note ce qui est lu n\'en est pas un');

        $this->browser->request('GET', '/ia/carte');
        $crawler = $this->browser->getCrawler();
        $pieces = $crawler->filter('[data-piece]')->each(static fn ($piece): string => $piece->text());
        self::assertStringContainsString('Les notes', $pieces[0], 'le morceau lu par deux tâches vient d\'abord');
        self::assertStringContainsString('Tri des notes', $pieces[0]);
        self::assertStringContainsString('chat', $pieces[0]);
        $gaps = $crawler->filter('.synapse-map-gaps li')->each(static fn ($gap): string => $gap->text());
        self::assertContains("« chat » donne à lire 30 % de texte qu'aucun morceau ne nomme (1\u{202F}500 signes par appel en moyenne). Voir la fiche", $gaps);
        self::assertContains('« chat » a fait 1 appel sans rien nommer de ce qu\'il donne à lire. Voir la fiche', $gaps);
    }

    public function testTheMapComparesWhatEachTaskLaunchesWithWhatTheLogSawSaysWhatItWritesAndDrawsTheTimeline(): void
    {
        $this->boot(tasks: true);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'App\\Message\\NoteWritten', at: '-150 minutes', parent: 'app:notes:lire');
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'App\\Message\\Other', parent: 'app:notes:lire');

        $this->browser->request('GET', '/ia/taches?periode=24h');
        $sorting = $this->browser->getCrawler()->filter('[data-task="sorting"]')->text();
        foreach (['Ce qu\'elle écrit', 'le thème de la note', 'Ce qu\'elle enchaîne', 'NoteWritten · 1 appel', 'Forgotten · rien vu', 'Other non déclaré · 1 appel'] as $expected) {
            self::assertStringContainsString($expected, $sorting);
        }

        $this->browser->request('GET', '/ia/carte?periode=24h');
        $crawler = $this->browser->getCrawler();
        $chains = $crawler->filter('[data-chain]')->each(static fn ($chain): array => [$chain->attr('data-chain'), $chain->text()]);
        self::assertSame(['undeclared', 'seen', 'idle'], array_column($chains, 0), 'ce qui a servi sans être déclaré, puis ce qui a servi, puis, replié, ce qui est déclaré sans avoir servi');
        self::assertCount(1, $crawler->filter('details.synapse-map-idle [data-chain="idle"]'));
        self::assertStringContainsString('Tri des notes → NoteWritten → chat', $chains[1][1]);
        self::assertStringContainsString('déclaré, rien vu', $chains[2][1]);
        $gaps = $crawler->filter('.synapse-map-gaps li')->each(static fn ($gap): string => $gap->text());
        self::assertContains('Le passage « app:notes:lire » (« Tri des notes ») a envoyé « Other » (1 appel, 0,010 USD), qu\'aucune de ses tâches ne déclare. Voir la fiche', $gaps);

        $rows = $crawler->filter('[data-timeline-row]');
        self::assertCount(1, $rows, 'seules les tâches qui ont servi ont leur ligne');
        $cells = $rows->first()->filter('li')->each(static fn ($cell): array => [(string) $cell->attr('data-level'), (string) $cell->attr('title')]);
        self::assertContains(\count($cells), [24, 25], 'une case par heure, la période commençant au début d\'une heure');
        $full = array_values(array_filter($cells, static fn (array $cell): bool => '0' !== $cell[0]));
        self::assertCount(2, $full, 'chaque appel dans la case de son heure');
        self::assertSame(['4', '4'], array_column($full, 0));
        self::assertMatchesRegularExpression('/^De \\d+ h à \\d+ h : 1 appel, 0,010 USD$/', $full[1][1]);
        self::assertStringEndsWith(' : 1 appel, 0,010 USD', end($cells)[1], 'la dernière case tient maintenant');
    }

    public function testTheListAndTheMapReadTheSameChosenPeriodInWholeDaysAndFallBackToSevenDays(): void
    {
        $this->boot(tasks: true);
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app:notes:lire', at: '-3 days');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app:notes:lire', at: 'today -6 days');
        $this->record('sorting', 'scripted-strong', Outcome::Answered, 10_000, origin: 'app:notes:lire', at: 'today -6 days -1 minute');

        $calls = function (string $period): array {
            $this->browser->request('GET', '/ia/carte?periode='.$period);
            $map = trim($this->browser->getCrawler()->filter('[data-slot="calls"]')->text());
            $this->browser->request('GET', '/ia/taches?periode='.$period);

            return [$map, trim($this->browser->getCrawler()->filter('[data-task="sorting"] > summary [data-slot="count"]')->text())];
        };

        self::assertSame(['0', 'rien vu'], $calls('24h'));
        self::assertSame(['0', 'rien vu'], $calls('3j'), 'trois jours : aujourd\'hui et les deux d\'avant');
        self::assertSame(['2', '2 appels, 0,020 USD'], $calls('7j'), 'sept jours entiers, celui d\'aujourd\'hui compris');
        self::assertSame(['2', '2 appels, 0,020 USD'], $calls('inconnue'));
        self::assertSame('7j', $this->browser->getCrawler()->filter('input[name="periode"][checked]')->attr('value'));

        $this->browser->request('GET', '/ia/');
        self::assertStringContainsString('0,020 USD', $this->browser->getCrawler()->filter('.app-stat')->last()->text(), 'l\'aperçu compte les mêmes sept jours');
        $this->browser->request('GET', '/ia/depenses?periode=7');
        self::assertStringContainsString('0,020 USD', $this->browser->getCrawler()->filter('.app-stat')->first()->text(), 'les dépenses aussi');
    }

    public function testTwoTasksOfTheSamePurposeAreCountedEachOnItsOwn(): void
    {
        $this->boot(tasks: SharedPurposeTestTasks::class);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'App\\Message\\NoteWritten');
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'App\\Message\\NoteWritten');
        $this->record('chat', 'scripted-strong', Outcome::Failed, 0, error: 'quota', origin: 'app:notes:lire');

        $this->browser->request('GET', '/ia/taches');

        $crawler = $this->browser->getCrawler();
        $count = static fn (string $task): string => trim($crawler->filter('[data-task="'.$task.'"] > summary [data-slot="count"]')->text());
        self::assertSame('2 appels, 0,020 USD', $count('chat'));
        self::assertSame('1 appel, 0,00 USD', $count('night'));
        self::assertCount(0, $crawler->filter('[data-task="chat"] > summary [data-slot="failed"]'), 'l\'échec de l\'une n\'est pas celui de l\'autre');
        self::assertCount(1, $crawler->filter('[data-task="night"] > summary [data-slot="failed"]'));
        self::assertStringContainsString('« chat », avec ceux de « Relire la nuit »', $crawler->filter('[data-task="chat"] [data-slot="sharing"]')->text(), 'le journal, lui, range les deux ensemble, et la fiche le dit');
    }

    public function testTheDocumentAndTheVersionsKeepTheTabTheyWereOpenedFromAndLeadBackToIt(): void
    {
        $this->boot();

        foreach (['/ia/reglages' => 'Modèles', '/ia/reglages/limites' => 'Limites', '/ia/reglages/fonctions' => 'Outils et options'] as $page => $tab) {
            foreach (['Les versions', 'Modifier en texte (avancé)'] as $link) {
                $this->browser->request('GET', $page);
                $this->browser->click($this->browser->getCrawler()->selectLink($link)->link());
                $crawler = $this->browser->getCrawler();

                self::assertSame(200, $this->statusCode());
                self::assertSame($tab, trim($crawler->filter('.synapse-tabs [aria-current="page"]')->text()), $link.' depuis '.$page);
                self::assertCount(1, $crawler->filter('a[href="'.$page.'"]:contains("← Les réglages")'));
            }
        }

        $this->browser->request('GET', '/ia/reglages/document?depuis=limits');
        $form = $this->browser->getCrawler()->filter('form[method="post"]');
        self::assertSame('unsaved', $form->attr('data-controller'), 'quitter sans enregistrer se demande');
        $this->browser->submit($form->form());
        self::assertTrue($this->browser->getResponse()->isRedirect('/ia/reglages/limites?enregistre=1'));

        $this->browser->request('GET', '/ia/reglages/versions?depuis=ailleurs');
        self::assertSame('Modèles', trim($this->browser->getCrawler()->filter('.synapse-tabs [aria-current="page"]')->text()));
    }

    public function testAWideTableFollowsTheRoomItsFrameLeavesInsteadOfScrollingSideways(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Answered, 1000, run: 'reponse-1');

        foreach (['/ia/reglages/catalogue' => '.synapse-catalog', '/ia/appels' => '.synapse-calls', '/ia/appels?vue=reponses' => '.synapse-calls'] as $address => $table) {
            $this->browser->request('GET', $address);
            self::assertCount(1, $this->browser->getCrawler()->filter('.synapse-fit > '.$table), $address);
        }

        $styles = (string) file_get_contents(\dirname(__DIR__, 2).'/public/admin.css');
        self::assertMatchesRegularExpression('/\.synapse-fit \{\s*container-type: inline-size;/', $styles, 'le tableau se mesure à son cadre, pas à l\'écran');
    }

    public function testAChoiceLeftToTheLevelOfItsTaskSaysWhichModelAndWhichEffortItGives(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['roles']['light']['thinking'] = 'low';
        $settings['purposes']['chat'] = ['model' => 'scripted-strong'];
        $this->boot(settings: $settings);

        $this->browser->request('GET', '/ia/reglages?a-part=sorting');
        $first = fn (string $task, string $choice): string => trim($this->browser->getCrawler()->filter('select[name="purposes['.$task.']['.$choice.']"] option')->first()->text());

        self::assertSame('Comme son niveau (scripted-light)', $first('sorting', 'model'));
        self::assertStringContainsString($settings['roles']['standard']['model'], $first('chat', 'model'), 'un autre choix n\'y change rien : la phrase dit ce que donne le premier');
        self::assertStringNotContainsString('scripted-strong', $first('chat', 'model'));
        self::assertStringStartsWith('Comme prévu (', $first('sorting', 'thinking'));
    }

    public function testAStageLeftAsPlannedSaysWhichModelAndWhichEffortItGives(): void
    {
        $this->boot(synapse: ['purposes' => StagedTestPurpose::class]);

        $this->browser->request('GET', '/ia/reglages');
        $row = $this->browser->getCrawler()->filter('[data-choice="note_care/effort-3"]');

        self::assertStringContainsString('scripted-strong', $row->filter('[data-slot="model"] option')->first()->text(), 'le modèle du niveau que l\'application prévoit pour cet étage');
        self::assertStringStartsWith('Comme prévu (', $row->filter('select[name$="[thinking]"] option')->first()->text());
    }

    public function testWhatAModelCanDoReadsAtTheKeyboardWithoutAnyMoreStopThanItsName(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages/catalogue');
        $row = $this->browser->getCrawler()->filter('tbody tr:contains("claude-haiku-4-5")');

        self::assertStringContainsString('Sait faire : lit les images, ', (string) $row->filter('td[data-label="Modèle"] [tabindex="0"]')->attr('data-tooltip'));
        self::assertCount(0, $row->filter('td[data-label="Sait faire"] [tabindex]'), 'une icône n\'arrête pas la touche de tabulation');
        self::assertNotSame('', (string) $row->filter('td[data-label="Sait faire"] [role="img"]')->first()->attr('aria-label'));
    }

    public function testTheSpendingChartHasARoundScaleAndItsFiguresReadWithoutHovering(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Answered, 730_000);
        $this->record('chat', 'scripted-light', Outcome::Answered, 200_000, at: '-1 day');

        $this->browser->request('GET', '/ia/depenses', ['periode' => '7']);
        $crawler = $this->browser->getCrawler();
        $marks = $crawler->filter('.synapse-scale-mark > span')->each(static fn (Crawler $mark): string => trim($mark->text()));

        self::assertSame(['0,50 USD', '1,00 USD', '1,50 USD'], $marks, 'la limite du jour, 1,50 USD, est le haut du graphique');
        self::assertSame(['0,20 USD', '0,73 USD'], $crawler->filter('details[data-slot="figures"] tbody td[data-numeric]')->each(static fn (Crawler $cell): string => trim($cell->text())), 'un jour sans dépense n\'y figure pas');
        self::assertCount(0, $crawler->filter('.app-chart [tabindex]'), 'aucune barre n\'arrête la touche de tabulation');

        $this->browser->request('GET', '/ia/depenses', ['periode' => '7', 'mesure' => 'appels']);
        self::assertSame(['1'], $this->browser->getCrawler()->filter('.synapse-scale-mark > span')->each(static fn (Crawler $mark): string => trim($mark->text())), 'un compte n\'a pas de demi-repère');
    }

    public function testTheListOfCallsKeepsTheNameOfEachFigureForANarrowScreenAndTheReasonOfAFailureUnderItsTask(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: 'quota');

        $this->browser->request('GET', '/ia/appels');
        $cells = $this->browser->getCrawler()->filter('.synapse-calls tbody td');

        self::assertSame(['durée', 'texte envoyé → reçu'], array_values(array_filter($cells->each(static fn (Crawler $cell): ?string => $cell->attr('data-label')))));
        self::assertStringContainsString('échoué', $cells->filter('[data-slot="detail"] [data-slot="outcome"]')->text());
        self::assertSame('—', trim($cells->filter('[data-slot="aside"]')->text()), 'un appel qui n\'a pas abouti et ne se paie pas n\'a pas de montant');
    }

    public function testErasingTheContentOfTheExchangesIsOfferedUnderTheListNotAboveIt(): void
    {
        $this->boot();
        $this->record('chat', 'scripted-light', Outcome::Answered, 1000);

        $this->browser->request('GET', '/ia/appels');
        $content = $this->content();

        self::assertGreaterThan(strpos($content, '</table>'), strpos($content, 'Effacer le contenu des échanges'));
    }

    public function testThePagesOfTheListOfCallsLeadToTheFirstAndToTheLastOne(): void
    {
        $this->boot();

        for ($call = 0; $call < 401; ++$call) {
            $this->record('chat', 'scripted-light', Outcome::Answered, 1000);
        }

        $pages = function (int $page): array {
            $this->browser->request('GET', '/ia/appels', ['page' => $page]);

            return $this->browser->getCrawler()->filter('.app-pagination li')->each(static fn (Crawler $item): string => trim($item->text()));
        };

        self::assertSame(['Précédente', '1', '2', '3', '…', '9', 'Suivante'], $pages(1));
        self::assertSame(['Précédente', '1', '2', '3', '4', '5', '6', '…', '9', 'Suivante'], $pages(4), 'des pages voisines se suivent sans points');
        self::assertSame(['Précédente', '1', '…', '3', '4', '5', '6', '7', '…', '9', 'Suivante'], $pages(5));
    }

    public function testWhatWouldChangeNamesEachSettingInWordsAndLeavesOutWhatIsEmptyOnBothSides(): void
    {
        $this->boot();
        $settings = SynapseTestKernel::settings();
        $first = $this->store()->current();
        self::assertNotNull($first);
        $this->editor()->save(['features' => ['voice_conversation' => 'off'], 'purposes' => ['chat' => ['thinking' => 'high']]] + $settings, 'compte-7');

        $this->browser->request('GET', '/ia/reglages/versions/'.$first->id);
        $rows = $this->browser->getCrawler()->filter('table tbody tr')->each(static fn (Crawler $row): array => $row->filter('td')->each(static fn (Crawler $cell): string => trim($cell->text())));

        self::assertSame([
            ['Option « La conversation vocale »features › voice_conversation', 'désactivée', 'toujours activée'],
            ['Tâche « chat » : effort de réflexionpurposes › chat › thinking', 'poussée', 'non réglé'],
        ], $rows, 'ni le modèle nul ni la liste de secours vide que la version écrit pour cette tâche');
    }

    public function testAChartWithoutSpendingDoesNotSayThereWasNoCall(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/depenses', ['periode' => '7']);
        self::assertStringContainsString('Aucun appel sur cette période', $this->content());

        $this->record('chat', 'scripted-light', Outcome::Failed, 0, error: 'raison');
        $this->browser->request('GET', '/ia/depenses', ['periode' => '7']);

        self::assertStringNotContainsString('Aucun appel sur cette période', $this->content());
        self::assertStringContainsString('Aucune dépense sur cette période', $this->content());
    }

    public function testAToolboxThatIsDownNeverPreventsGoingBackToAVersion(): void
    {
        $this->boot(services: ['app.mcp_tools' => DownMcpToolbox::class]);
        $first = $this->store()->current();
        self::assertNotNull($first);
        $this->editor()->save(['tools' => ['look_up' => 'off', 'far_away' => 'off']] + SynapseTestKernel::settings(), 'compte-7');

        $this->browser->request('GET', '/ia/reglages/versions/'.$first->id);
        self::assertStringContainsString('Outil « far_away »', $this->content(), 'son nom technique, faute de mieux');
        self::assertStringNotContainsString('Outil « look_up »', $this->content());

        $token = $this->browser->getCrawler()->filter('input[name="_token"]')->first()->attr('value');
        $this->browser->request('POST', '/ia/reglages/versions/'.$first->id, ['_token' => $token]);
        self::assertTrue($this->browser->getResponse()->isRedirect());
        self::assertSame([], $this->store()->current()->document['tools'] ?? []);
    }

    #[TestWith(['/ia/appels?jour=%00'])]
    #[TestWith(['/ia/appels?periode=%00/%00'])]
    #[TestWith(['/ia/depenses?periode=mois&mois=%00'])]
    #[TestWith(['/ia/depenses?periode=dates&du=%00&au=%00'])]
    public function testADateThatCannotBeReadIsLeftOut(string $address): void
    {
        $this->boot();

        $this->browser->request('GET', $address);

        self::assertSame(200, $this->browser->getResponse()->getStatusCode());
    }

    public function testAVersionSavedWithoutAnAccountSaysInWordsWhereItComesFrom(): void
    {
        $this->boot();
        $this->editor()->save(SynapseTestKernel::settings(), 'écran');
        $this->browser->request('GET', '/ia/reglages/versions');
        self::assertStringContainsString('une personne non connectée', $this->content());

        self::assertSame('la console (deploy)', AdminScreen::authorLabel('console:deploy'));
        self::assertSame('la console', AdminScreen::authorLabel('console:'));
        self::assertSame('compte-7', AdminScreen::authorLabel('compte-7'));
    }

    public function testAPriceAlwaysHasTwoDecimalsAndMoreOnlyWhenItIsWrittenSo(): void
    {
        $this->boot();

        self::assertSame(['0,50 USD', '2,00 EUR', '0,075 USD', '1 200,00 USD'], [AdminScreen::price(0.5, 'USD'), AdminScreen::price(2, 'EUR'), AdminScreen::price(0.075, 'USD'), AdminScreen::price(1200, 'USD')]);
    }

    public function testACallSaysInWordsWhereItWasServedAndDoesNotRepeatItsStage(): void
    {
        $this->boot();
        $call = $this->record('chat', 'scripted-light', Outcome::Answered, 1000);

        $this->browser->request('GET', '/ia/appels/'.$call->id);

        self::assertStringContainsString('monde entier', $this->content());
        self::assertStringNotContainsString('· global', $this->content());

        $this->log()->record(new CallRecord(Uuid::v7()->toRfc4122(), 'assistant.voix', Role::Voice, 'scripted-voice', 'global', new \DateTimeImmutable(), 800, Outcome::Answered, 100, 0, 0, 20, 0, 0, 500, Currency::Usd, 500, Currency::Usd, null, 'anne', null, null, stage: 'voix'));
        $this->browser->request('GET', '/ia/appels', ['usage' => 'assistant.voix']);
        self::assertSame('assistant · voix · scripted-voice', trim($this->browser->getCrawler()->filter('.synapse-calls [data-slot="detail"]')->text()));
    }

    public function testACallOpensOnTheFirstSectionThatHasSomethingToReadAndItsProseIsNotInCode(): void
    {
        $this->boot();
        $call = $this->record('chat', 'scripted-light', Outcome::Answered, 1000);
        $this->service('test.call_traces', CallTraces::class)->record(new CallTrace($call->id, new \DateTimeImmutable(), null, [['role' => 'user', 'text' => 'Où est la fiche 12 ?', 'files' => 0, 'tool' => null]], [], null, [], null, null, null));

        $this->browser->request('GET', '/ia/appels/'.$call->id);

        self::assertStringContainsString('Où est la fiche 12 ?', $this->content(), 'sans instructions, la page s\'ouvre sur les messages');
        self::assertSame('Où est la fiche 12 ?', trim($this->browser->getCrawler()->filter('pre[data-prose]')->first()->text()));
    }

    public function testAnEmptyLimitReadsNoLimitWithoutItsUnitBehind(): void
    {
        $this->boot();
        $this->browser->request('GET', '/ia/reglages/limites');
        $field = $this->browser->getCrawler()->filter('.synapse-unit > input[value=""]')->first();

        self::assertSame('pas de limite', $field->attr('placeholder'));
        self::assertMatchesRegularExpression('/\.synapse-unit > input:placeholder-shown \+ \.synapse-unit-label \{\s*display: none;/', (string) file_get_contents(\dirname(__DIR__, 2).'/public/admin.css'));
    }

    /**
     * @param array<string, mixed>|null   $admin    la configuration des pages ; nulle, elles sont ouvertes
     * @param array<string, mixed>        $traces   la configuration des traces
     * @param bool                        $debug    le mode développement
     * @param array<string, mixed>        $synapse  le reste de la configuration du paquet
     * @param bool|class-string<TaskList> $tasks    vrai pour que l'application déclare ses tâches d'essai, ou la liste de ses tâches
     * @param array<string, mixed>|null   $settings les premiers réglages ; nuls, ceux de l'essai
     * @param array<string, class-string> $services des services de l'application
     */
    private function boot(?array $admin = null, array $traces = [], bool $debug = true, array $synapse = [], bool|string $tasks = false, ?array $settings = null, array $services = []): void
    {
        $this->kernel = new SynapseTestKernel(['admin' => $admin ?? ['role' => null], 'traces' => $traces] + $synapse, withChat: true, debug: $debug, withTasks: $tasks, services: $services);
        $this->kernel->boot();

        $manager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->editor()->save($settings ?? SynapseTestKernel::settings(), 'compte-7');
        $this->browser = $this->service('test.client', KernelBrowser::class);
        $this->browser->disableReboot();
    }

    public function testTheCardOfATaskShowsEachConsigneThatReallyLeavesWithItsWeightAndTheWayToChangeIt(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $this->record('chat', 'scripted-strong', Outcome::Answered, 10_000, origin: 'App\\Message\\NoteWritten', brief: new BriefReading([new BriefPiece('Consigne de la discussion', 900), new BriefPiece('Les notes', 100, 2)], 1_000, 0));
        $this->sendPrompt('discussion', ['do' => 'save', 'text' => 'Aide vraiment {{ prenom }}, avec garder_note.']);
        self::assertSame(303, $this->statusCode());

        $this->browser->request('GET', '/ia/taches');

        $card = $this->browser->getCrawler()->filter('[data-task="chat"] [data-slot="sends"]');
        self::assertSame(['discussion', 'discussion.rappel'], $card->filter('[data-prompt]')->each(static fn ($row): string => (string) $row->attr('data-prompt')), 'dans l\'ordre où elles partent');
        $first = $card->filter('[data-prompt="discussion"]');
        self::assertStringContainsString('Aide vraiment prenom, avec garder_note.', $first->filter('pre')->text(), 'le texte qui part, pas celui du code');
        self::assertSame('prenom', $first->filter('pre mark')->text());
        self::assertStringContainsString('modifiée', $first->filter('.app-badge')->text());
        self::assertStringContainsString("Part à chaque appel · 900\u{202F}signes", str_replace("\u{A0}", "\u{202F}", str_replace('900 signes', "900\u{202F}signes", $first->text())));
        self::assertStringContainsString('/ia/taches/consignes/discussion?', (string) $first->filter('a')->attr('href'));
        self::assertStringContainsString('Part quand une note est ouverte', $card->filter('[data-prompt="discussion.rappel"]')->text());
        $rest = $card->filter('.synapse-map-reads')->text();
        self::assertStringContainsString('Les notes', $rest);
        self::assertStringNotContainsString('Consigne de la discussion', $rest, 'une consigne ne se lit pas deux fois');
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-task="sorting"] [data-prompt]'));
    }

    public function testAConsigneIsReadPreviewedSavedAndGivenBackToTheCodeFromItsPage(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $prompts = $this->service(Prompts::class, Prompts::class);
        $values = ['prenom' => 'Zoé', 'faits' => 'rien'];

        $this->browser->request('GET', '/ia/taches/consignes/discussion');
        self::assertSame(200, $this->statusCode());
        $page = $this->browser->getCrawler();
        self::assertSame(TestPrompts::TEXT, trim($page->filter('textarea[name="text"]')->text(normalizeWhitespace: false)));
        self::assertSame(['prenom', 'faits'], $page->filter('[data-variable]')->each(static fn ($row): string => (string) $row->attr('data-variable')));
        self::assertStringContainsString('{{ prenom }}', $page->filter('[data-variable="prenom"]')->text());
        self::assertCount(0, $page->filter('button[value="restore"]'), 'rien à rendre au code');

        $this->sendPrompt('discussion', ['do' => 'preview', 'text' => 'Aide {{ prenom }} avec garder_note.']);
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('Aide Camille avec garder_note.', $this->browser->getCrawler()->filter('[data-slot="preview"] pre')->text());
        self::assertStringStartsWith('Tu aides Zoé', $prompts->text('discussion', $values), 'un aperçu n\'enregistre rien');

        $this->sendPrompt('discussion', ['do' => 'save', 'text' => 'Aide {{ prenom }} avec garder_note.', 'note' => 'plus court']);
        self::assertSame(303, $this->statusCode());
        $this->browser->followRedirect();
        self::assertStringContainsString('jouer le banc d\'essai.', $this->browser->getCrawler()->filter('.app-alert')->text(), 'ce qu\'il faut faire après un changement');
        self::assertStringContainsString('par une personne non connectée', $this->browser->getCrawler()->filter('[data-version]')->text());
        self::assertStringContainsString('plus court', $this->browser->getCrawler()->filter('[data-version]')->text());
        self::assertSame('Aide Zoé avec garder_note.', $prompts->text('discussion', $values));

        $this->sendPrompt('discussion', ['do' => 'restore']);
        self::assertSame(303, $this->statusCode());
        self::assertStringStartsWith('Tu aides Zoé', $prompts->text('discussion', $values));

        $this->browser->request('GET', '/ia/taches/consignes/discussion');
        $again = $this->browser->getCrawler()->filter('[data-version] a')->attr('href');
        $this->browser->request('GET', (string) $again);
        self::assertSame('Aide {{ prenom }} avec garder_note.', trim($this->browser->getCrawler()->filter('textarea[name="text"]')->text(normalizeWhitespace: false)), 'une version passée se reprend dans la zone de texte');
        self::assertStringStartsWith('Tu aides Zoé', $prompts->text('discussion', $values), 'sans rien changer avant l\'enregistrement');
    }

    public function testAConsigneOpensInAFullPageWindowThatClosesOnTheCardItWasOpenedFrom(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $this->browser->request('GET', '/ia/taches');
        $card = $this->browser->getCrawler()->filter('details[data-task="chat"]');
        $open = (string) $card->filter('[data-prompt="discussion"] a')->attr('href');

        $this->browser->request('GET', $open);
        $window = $this->browser->getCrawler()->filter('dialog.synapse-window[open]');
        self::assertCount(1, $window, 'ouverte par le serveur : elle se lit sans script');
        $close = $window->filter('[data-synapse-window-target="close"]')->attr('href');
        self::assertSame('/ia/taches#'.$card->attr('id'), $close);

        $this->browser->request('POST', (string) $window->filter('form#synapse-prompt-form')->attr('action'), ['do' => 'save', 'text' => 'Aide {{ prenom }} avec garder_note, {{ faits }}.', '_token' => $this->token()]);
        self::assertSame(303, $this->statusCode());
        $this->browser->followRedirect();
        self::assertSame($close, $this->browser->getCrawler()->filter('[data-synapse-window-target="close"]')->attr('href'), 'un enregistrement ne perd pas le chemin du retour');

        $this->browser->request('GET', '/ia/taches/consignes/discussion', ['depuis' => 'ailleurs']);
        self::assertSame($close, $this->browser->getCrawler()->filter('[data-synapse-window-target="close"]')->attr('href'), 'une fiche inconnue ne se suit pas');
    }

    public function testTheVariablesAndTheWordsToKeepOfAConsigneAreEachAddedByAClickFromTheList(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $this->browser->request('GET', '/ia/taches/consignes/discussion');

        $page = $this->browser->getCrawler()->filter('[data-controller="synapse-prompt"]');
        $words = $page->filter('button[data-synapse-prompt-target="word"]');
        self::assertSame([
            ['{{ prenom }}', 'prenom', 'variable', true],
            ['{{ faits }}', 'faits', 'variable', false],
            ['garder_note', '', 'kept', true],
        ], $words->each(static fn (Crawler $word): array => [$word->attr('data-word'), (string) $word->attr('data-name'), $word->attr('data-kind'), null !== $word->attr('data-expected')]), 'une variable que le texte du code n\'emploie pas peut y manquer');
        self::assertSame(['button', 'button', 'button'], $words->each(static fn (Crawler $word): string => (string) $word->attr('type')), 'un clic n\'envoie pas le formulaire');
        self::assertCount(3, $page->filter('button[data-synapse-prompt-target="word"][disabled]'), 'sans script, un mot se lit et ne se clique pas');
        self::assertMatchesRegularExpression('/\.synapse-marked,\s+\.synapse-window \.app-field textarea \{\s*flex: 1;/', (string) file_get_contents(\dirname(__DIR__, 2).'/public/admin.css'), 'la zone de texte remplit la fenêtre, même dans le gabarit d\'une application qui la pose seule');
        self::assertCount(1, $page->filter('[data-synapse-prompt-target="marks"][aria-hidden="true"] + textarea[data-synapse-prompt-target="text"]'), 'le texte répété ne se lit pas deux fois');
    }

    public function testAVariablePastedWithNoBreakSpacesCountsAsTheOthers(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $this->sendPrompt('discussion', ['do' => 'save', 'text' => "Aide {{\u{A0}prenom\u{A0}}} avec garder_note."]);
        self::assertSame(303, $this->statusCode(), 'elle n\'est ni perdue ni inconnue');

        $this->browser->request('GET', '/ia/taches');
        self::assertStringContainsString('prenom le prénom de la personne', $this->browser->getCrawler()->filter('[data-task="chat"] [data-prompt="discussion"]')->text());
        self::assertSame('Aide Zoé avec garder_note.', $this->service(Prompts::class, Prompts::class)->text('discussion', ['prenom' => 'Zoé', 'faits' => '']));
    }

    public function testAConsigneThatLosesWhatTheCodeNeedsIsOnlySavedOnceConfirmed(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);

        $this->sendPrompt('discussion', ['do' => 'save', 'text' => 'Aide la personne.']);
        self::assertSame(422, $this->statusCode());
        $page = $this->browser->getCrawler();
        self::assertStringContainsString('« garder_note » n\'y est plus', $page->filter('[role="alert"]')->text());
        self::assertSame('Aide la personne.', trim($page->filter('textarea[name="text"]')->text()), 'la saisie reste');
        self::assertCount(1, $page->filter('button[value="confirm"]'));

        $this->sendPrompt('discussion', ['do' => 'confirm', 'text' => 'Aide {{ ville }}.']);
        self::assertSame(422, $this->statusCode(), 'une variable inconnue ne se confirme pas');

        $this->sendPrompt('discussion', ['do' => 'confirm', 'text' => 'Aide la personne.']);
        self::assertSame(303, $this->statusCode());
        self::assertSame('Aide la personne.', $this->service(Prompts::class, Prompts::class)->text('discussion', ['prenom' => 'Zoé', 'faits' => '']));
    }

    public function testAPreviewNeverSavesAndTheReturnsOfTheBrowserCountForOneSign(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $store = $this->service('test.prompt_store', PromptStore::class);
        $long = rtrim(str_repeat("Une ligne.\r\n", 5_100));
        self::assertGreaterThan(Prompt::LONGEST, mb_strlen($long));

        $this->sendPrompt('discussion', ['do' => 'preview', 'text' => $long]);
        self::assertSame(200, $this->statusCode());
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-slot="preview"]'));

        $this->sendPrompt('discussion', ['do' => 'save', 'text' => $long]);
        self::assertSame(422, $this->statusCode(), 'il a perdu une variable et un mot protégé');
        self::assertCount(1, $this->browser->getCrawler()->filter('button[value="confirm"]'));

        $this->sendPrompt('discussion', ['do' => 'preview', 'text' => 'Aide {{ ville }}.']);
        self::assertSame(422, $this->statusCode());
        self::assertSame([], $store->current(), 'rien ne s\'est enregistré');
    }

    public function testTheEnterKeySavesAConsigneInsteadOfPreviewingIt(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $this->browser->request('GET', '/ia/taches/consignes/discussion');

        self::assertSame('save', $this->browser->getCrawler()->filter('button[form="synapse-prompt-form"]')->first()->attr('value'));
    }

    public function testATextSavedByAnotherPersonMeanwhileIsOnlyReplacedOnceConfirmed(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $prompts = $this->service(Prompts::class, Prompts::class);
        $this->browser->request('GET', '/ia/taches/consignes/discussion');
        $seen = (string) $this->browser->getCrawler()->filter('input[name="seen"]')->attr('value');
        self::assertSame('', $seen, 'aucune version encore');
        $this->sendPrompt('discussion', ['do' => 'save', 'seen' => $seen, 'text' => 'Aide {{ prenom }} avec garder_note.']);
        self::assertSame(303, $this->statusCode());

        $this->sendPrompt('discussion', ['do' => 'save', 'seen' => $seen, 'text' => 'Seconde {{ prenom }} avec garder_note.']);
        self::assertSame(422, $this->statusCode());
        self::assertStringContainsString('a changé pendant que vous l\'écriviez : une personne non connectée l\'a enregistrée', $this->browser->getCrawler()->filter('[role="alert"]')->text());
        self::assertSame('Aide Zoé avec garder_note.', $prompts->text('discussion', ['prenom' => 'Zoé', 'faits' => '']));

        $this->sendPrompt('discussion', ['do' => 'save', 'seen' => $seen, 'text' => 'Aide {{ prenom }} avec garder_note.']);
        self::assertSame(303, $this->statusCode(), 'le même texte ne remplace rien');

        $this->sendPrompt('discussion', ['do' => 'confirm', 'seen' => $seen, 'text' => 'Seconde {{ prenom }} avec garder_note.']);
        self::assertSame(303, $this->statusCode());
        self::assertSame('Seconde Zoé avec garder_note.', $prompts->text('discussion', ['prenom' => 'Zoé', 'faits' => '']));

        $first = $this->service('test.prompt_store', PromptStore::class)->history('discussion')[1]->id;
        $this->browser->request('GET', '/ia/taches/consignes/discussion', ['version' => $first, 'enregistre' => 1]);
        self::assertStringNotContainsString('C\'est enregistré', $this->browser->getCrawler()->filter('dialog')->text(), 'un brouillon n\'est pas enregistré');
    }

    public function testTheLastSavedVersionOfAConsigneServesEvenWhenTheClockWentBack(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $store = $this->service('test.prompt_store', PromptStore::class);
        $save = static fn (string $at, ?string $text) => $store->add(new PromptVersion(Uuid::v7()->toRfc4122(), 'discussion', new \DateTimeImmutable($at), 'compte-7', null, $text, TestPrompts::TEXT));
        $save('2026-10-25 02:50:00', 'Aide {{ prenom }} avec garder_note.');
        $save('2026-10-25 02:10:00', null);

        self::assertNull($store->history('discussion')[0]->text);
        self::assertStringStartsWith('Tu aides Zoé', $this->service(Prompts::class, Prompts::class)->text('discussion', ['prenom' => 'Zoé', 'faits' => '']), 'le retour au code, enregistré en dernier, tient');
    }

    public function testATextTheCodeTookOverIsSaidInsteadOfAComparisonThatShowsNothing(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $this->service('test.prompt_store', PromptStore::class)->add(new PromptVersion(Uuid::v7()->toRfc4122(), 'discussion', new \DateTimeImmutable('-1 day'), 'compte-7', null, TestPrompts::TEXT, 'Un ancien texte du code.'));

        $this->browser->request('GET', '/ia/taches/consignes/discussion');

        $window = $this->browser->getCrawler()->filter('dialog');
        self::assertStringContainsString('Le code a repris votre texte', $window->filter('.app-alert')->text());
        self::assertCount(0, $window->filter('.synapse-changes'));
        self::assertCount(1, $window->filter('button[value="restore"]'));
        $this->sendPrompt('discussion', ['do' => 'restore']);
        $this->browser->followRedirect();
        self::assertCount(0, $this->browser->getCrawler()->filter('button[value="restore"]'), 'la consigne suit de nouveau le code');
    }

    public function testATextOfTheCodeThatChangedUnderASavedConsigneIsSaidWithWhatChangedAndReplacesNothing(): void
    {
        $this->boot(tasks: true, services: [TestPrompts::class => TestPrompts::class]);
        $this->service('test.prompt_store', PromptStore::class)->add(new PromptVersion(Uuid::v7()->toRfc4122(), 'discussion', new \DateTimeImmutable('-1 day'), 'compte-7', null, 'Aide {{ prenom }} avec garder_note.', "Tu aides {{ prenom }} à trier ses notes.\nPour en garder une, appelle garder_note."));

        $this->browser->request('GET', '/ia/taches');
        self::assertStringContainsString('le code a changé depuis', $this->browser->getCrawler()->filter('[data-prompt="discussion"]')->text());

        $this->browser->request('GET', '/ia/taches/consignes/discussion');
        $changes = $this->browser->getCrawler()->filter('[data-slot="code-changes"] .synapse-changes [data-kind]');
        self::assertSame(['removed', 'added', 'same'], $changes->each(static fn ($line): string => (string) $line->attr('data-kind')));
        self::assertStringContainsString('à trier', $changes->eq(0)->text());
        self::assertStringContainsString('à ranger', $changes->eq(1)->text());
        self::assertSame('Aide Zoé avec garder_note.', $this->service(Prompts::class, Prompts::class)->text('discussion', ['prenom' => 'Zoé', 'faits' => '']));
    }

    public function testAConsigneAsksForTheRightAndTheFormTokenAndDoesNotExistUndeclared(): void
    {
        $this->boot([], services: [TestPrompts::class => TestPrompts::class]);
        $this->browser->request('GET', '/ia/taches/consignes/discussion');
        self::assertSame(403, $this->statusCode(), 'les pages demandent ROLE_ADMIN');
        $this->kernel->shutdown();

        $this->boot(services: [TestPrompts::class => TestPrompts::class]);
        $this->browser->request('GET', '/ia/taches/consignes/inconnue');
        self::assertSame(404, $this->statusCode());
        $this->browser->request('POST', '/ia/taches/consignes/discussion', ['do' => 'save', 'text' => 'Aide {{ prenom }} : garder_note.', '_token' => 'faux']);
        self::assertSame(403, $this->statusCode());
        self::assertSame([], $this->service('test.prompt_store', PromptStore::class)->current());
    }

    /**
     * @param array<string, string> $form
     */
    private function sendPrompt(string $name, array $form): void
    {
        $this->browser->request('POST', '/ia/taches/consignes/'.$name, $form + ['_token' => $this->token()]);
    }

    /**
     * @param list<string>|null $offered les outils offerts à l'appel
     * @param list<string>|null $called  ceux que le modèle a demandés
     */
    private function record(string $purpose, string $model, Outcome $outcome, int $micros, ?string $error = null, ?string $run = null, ?string $origin = null, ?string $case = null, string $at = 'now', ?array $offered = null, ?array $called = null, ?BriefReading $brief = null, ?string $parent = null): CallRecord
    {
        $record = new CallRecord(Uuid::v7()->toRfc4122(), $purpose, Role::Standard, $model, 'global', new \DateTimeImmutable($at), 800, $outcome, 100, 0, 0, 20, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, $error, 'anne', null, $run, origin: $origin, originCase: $case, originParent: $parent, toolsOffered: $offered, toolsCalled: $called, brief: $brief?->toArray());
        $this->log()->record($record);

        return $record;
    }

    /**
     * @phpstan-impure
     *
     * @return list<string>
     */
    private function gapsOfTheMap(): array
    {
        $this->browser->request('GET', '/ia/carte');

        return $this->browser->getCrawler()->filter('.synapse-map-gaps li')->each(static fn ($gap): string => $gap->text());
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
