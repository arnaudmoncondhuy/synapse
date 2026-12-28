<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Agent\CodeSandbox;
use ArnaudMoncondhuy\Synapse\Agent\ComputedResult;
use ArnaudMoncondhuy\Synapse\Agent\Step;
use ArnaudMoncondhuy\Synapse\Agent\ToolFailure;
use ArnaudMoncondhuy\Synapse\Agent\WebBrowser;
use ArnaudMoncondhuy\Synapse\Bridge\Web\Bubble;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatExtension;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatScreen;
use ArnaudMoncondhuy\Synapse\Bridge\Web\Markdown;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\KeptImage;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\SearchClosed;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\AccountCipher;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestChatSetup;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestFiles;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestWake;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\VoicePurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\WatchedReceiver;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use ArnaudMoncondhuy\Synapse\TitleSource;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;

final class ChatPagesTest extends TestCase
{
    private SynapseTestKernel $kernel;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->boot();
    }

    /**
     * @param array<string, mixed>        $synapse
     * @param array<string, class-string> $services
     */
    private function boot(array $synapse = [], array $services = []): void
    {
        $this->kernel = new SynapseTestKernel($synapse, withChat: true, services: $services);
        $this->kernel->boot();

        $manager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->service('test.editor', SettingsEditor::class)->save(SynapseTestKernel::settings(), 'compte-7');
        $this->browser = $this->service('test.client', KernelBrowser::class);
        $this->browser->disableReboot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAPersonSeesHerOwnSpendingAndOnlyHerShareOfEveryonesTotal(): void
    {
        $log = $this->service('test.call_log', CallLog::class);
        foreach ([['anne', 'chat', 30_000], ['anne', 'research', 10_000], ['paul', 'chat', 60_000]] as [$account, $purpose, $micros]) {
            $log->record(new CallRecord(Uuid::v7()->toRfc4122(), $purpose, Role::Standard, 'claude-test', 'global', new \DateTimeImmutable(), 800, Outcome::Answered, 100, 0, 0, 20, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, null, $account, null, null));
        }

        $this->browser->request('GET', '/assistant/consommation', ['periode' => '7j']);

        self::assertSame(200, $this->statusCode());
        $stats = $this->browser->getCrawler()->filter('.app-stat-value')->each(static fn ($value): string => trim($value->text()));
        self::assertSame(['0,040 USD', '2', '40 %'], $stats, 'sa dépense, ses appels, sa part des 0,10 USD de tous');
        self::assertStringContainsString('de 0,10 USD pour toute l\'application', $this->content());
        self::assertSame(['chat', 'research'], $this->browser->getCrawler()->filter('tbody td[data-slot="title"]')->each(static fn ($cell): string => $cell->text()), 'seulement ses usages à elle');
    }

    public function testAPersonSeesHerOwnLimitsAsSimpleCardsWithoutAnythingToChange(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['ceilings'] = ['daily' => 1.0, 'person_hourly' => 10, 'gestures' => ['check_note' => ['max' => 4]]];
        $this->service('test.editor', SettingsEditor::class)->save($settings, 'compte-7');
        $log = $this->service('test.call_log', CallLog::class);
        foreach ([['anne', 1], ['anne', 1], ['paul', 5]] as [$account, $times]) {
            for ($i = 0; $i < $times; ++$i) {
                $log->record(new CallRecord(Uuid::v7()->toRfc4122(), 'chat', Role::Standard, 'claude-test', 'global', new \DateTimeImmutable(), 800, Outcome::Answered, 100, 0, 0, 20, 0, 0, 10_000, Currency::Usd, 10_000, Currency::Usd, null, $account, null, null));
            }
        }
        $this->service(GestureQuota::class, GestureQuota::class)->record('check_note', 'anne');

        $this->browser->request('GET', '/assistant/consommation');

        $crawler = $this->browser->getCrawler()->filter('[data-slot="limits"]');
        $cards = $crawler->filter('.synapse-limit')->each(static fn ($card): string => trim((string) preg_replace('/\s+/u', ' ', $card->text())));
        self::assertSame(['Vos demandes 20 % utilisés Sur la dernière heure', 'Check note 25 % utilisés Réinitialisation à minuit', 'Toute l\'application 7 % utilisés Réinitialisation à minuit'], $cards, 'ses demandes et ses gestes à elle, et la limite de toute l\'application');
        self::assertCount(0, $crawler->filter('button, input, dialog'), 'elle les voit sans pouvoir les changer');
        self::assertStringNotContainsString('USD', $crawler->text(), 'aucun montant de l\'application');
    }

    public function testAPersonSeesTheShareOfHerOwnMonthAndDayWhenTheyHaveACeiling(): void
    {
        $settings = SynapseTestKernel::settings();
        $settings['ceilings'] = ['accounts' => ['daily' => 0.1, 'monthly' => 0.4]];
        $this->service('test.editor', SettingsEditor::class)->save($settings, 'compte-7');
        $log = $this->service('test.call_log', CallLog::class);
        foreach (['anne' => 40_000, 'paul' => 90_000] as $account => $micros) {
            $log->record(new CallRecord(Uuid::v7()->toRfc4122(), 'chat', Role::Standard, 'claude-test', 'global', new \DateTimeImmutable(), 800, Outcome::Answered, 100, 0, 0, 20, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, null, $account, null, null));
        }

        $this->browser->request('GET', '/assistant/consommation');

        $limits = $this->browser->getCrawler()->filter('[data-slot="limits"]');
        self::assertSame(['Votre dépense du jour 40 % utilisés Réinitialisation à minuit', 'Votre dépense du mois 10 % utilisés Réinitialisation le 1er à minuit'], $limits->filter('.synapse-limit')->each(static fn ($card): string => trim((string) preg_replace('/\s+/u', ' ', $card->text()))));
        self::assertStringNotContainsString('paul', $limits->text(), 'rien de ce que les autres ont dépensé');
    }

    public function testAPersonWhoHasNotCalledTheAssistantYetSeesHerSpendingPage(): void
    {
        $this->browser->request('GET', '/assistant/consommation');

        self::assertSame(200, $this->statusCode());
    }

    public function testAnApplicationWithoutAccountsHasNoSpendingPage(): void
    {
        $this->service(TestChatSetup::class, TestChatSetup::class)->account = null;
        $this->browser->request('GET', '/assistant/consommation');

        self::assertSame(404, $this->statusCode());
    }

    public function testAPersonSeesOnlyHerOwnThreads(): void
    {
        $this->thread('anne', 'Fil d\'Anne');
        $paul = $this->thread('paul', 'Fil de Paul');

        $this->browser->request('GET', '/assistant/');
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('Fil d&#039;Anne', $this->content());
        self::assertStringNotContainsString('Fil de Paul', $this->content());

        $this->browser->request('GET', '/assistant/fil', ['conversation' => $paul->id]);
        self::assertStringNotContainsString('Fil de Paul', $this->content(), 'le fil d\'un autre ne se montre pas');

        $this->browser->request('POST', '/assistant/'.$paul->id.'/nom', ['_token' => $this->token(), 'title' => 'Pris']);
        self::assertSame(404, $this->statusCode(), 'ni ne se renomme');
        self::assertSame('Fil de Paul', $this->chat()->find($paul->id, 'paul')?->title);
    }

    public function testEachPageListsOnlyTheThreadsOfItsOwnSubject(): void
    {
        $this->thread('anne', 'Fil général');
        $this->thread('anne', 'Fil du projet', 'projet:1');

        $this->browser->request('GET', '/assistant/');
        self::assertStringContainsString('Fil général', $this->content());
        self::assertStringNotContainsString('Fil du projet', $this->content(), 'un fil qui ne s\'ouvrirait pas ici n\'y est pas listé');

        $this->browser->request('GET', '/assistant/', ['subject' => 'projet:1']);
        self::assertStringContainsString('Fil du projet', $this->content());
        self::assertStringNotContainsString('Fil général', $this->content());
    }

    public function testTheListBesideTheChatShowsTheTenLatestThreadsThenLinksToAllOfThem(): void
    {
        for ($i = 1; $i <= 11; ++$i) {
            $this->thread('anne', 'Fil '.$i);
        }

        $this->browser->request('GET', '/assistant/');
        $list = $this->browser->getCrawler()->filter('.synapse-chat-side');

        self::assertCount(10, $list->filter('.app-nav-item'));
        self::assertStringContainsString('Voir plus de conversations', $list->text());
        self::assertSame('/assistant/conversations', $list->selectLink('Voir plus de conversations')->attr('href'));

        $this->browser->request('GET', '/assistant/conversations');
        self::assertCount(11, $this->browser->getCrawler()->filter('tbody tr'), 'la page de tous les fils les montre tous');
    }

    public function testAllThreadsCanBeSearchedByTheirNameAndByWhatWasSaidInThem(): void
    {
        $this->thread('anne', 'Devis Martin');
        $said = $this->thread('anne', 'Sans rapport');
        $this->service('test.conversations', Conversations::class)->replaceFrom($said->id, 0, [
            new ConversationMessage('m1', $said->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Le câble est débranché']]], new \DateTimeImmutable()),
        ]);
        $this->thread('anne', 'Autre chose');
        $this->thread('paul', 'Devis de Paul');

        $this->browser->request('GET', '/assistant/conversations', ['q' => 'devis']);
        self::assertSame(['Devis Martin'], $this->titlesListed(), 'par le nom, sans la casse, et seulement les siens');

        $this->browser->request('GET', '/assistant/conversations', ['q' => 'DÉBRANCHÉ']);
        self::assertSame(['Sans rapport'], $this->titlesListed(), 'par ce qui s\'y est dit, accents compris');

        $this->browser->request('GET', '/assistant/conversations', ['q' => '100%']);
        self::assertSame([], $this->titlesListed(), 'un joker tapé se cherche tel quel');
    }

    public function testThePageOfEncryptedThreadsHasNoSearchFieldAndAnOldSearchLinkSaysWhy(): void
    {
        $this->kernel->shutdown();
        $this->boot(['conversation_cipher' => 'app.cipher'], ['app.cipher' => AccountCipher::class]);
        $this->thread('anne', 'Devis Martin');
        $this->thread('anne', 'Autre chose');

        $page = $this->browser->request('GET', '/assistant/conversations');
        self::assertCount(0, $page->filter('form[role=search]'));
        self::assertStringNotContainsString('Cherchez dans', $page->text());
        self::assertStringNotContainsString(SearchClosed::MESSAGE, $page->text());
        self::assertCount(2, $this->titlesListed(), 'les fils se listent sous leur nom');

        $page = $this->browser->request('GET', '/assistant/conversations', ['q' => 'devis']);
        self::assertStringContainsString(SearchClosed::MESSAGE, $page->text());
        self::assertCount(2, $this->titlesListed(), 'aucune liste vide qui ferait croire que rien ne correspond');
    }

    public function testAThreadThatNoLongerOpensIsShownWithASentenceInsteadOfItsClosedText(): void
    {
        $this->kernel->shutdown();
        $this->boot(['conversation_cipher' => 'app.cipher'], ['app.cipher' => AccountCipher::class]);
        $said = $this->thread('anne', 'Devis Martin');
        $this->service('test.conversations', Conversations::class)->replaceFrom($said->id, 0, [
            new ConversationMessage('m1', $said->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Le câble est débranché']]], new \DateTimeImmutable()),
        ]);
        AccountCipher::$root = 'une autre clé';

        try {
            $this->browser->request('GET', '/assistant/conversations');
            self::assertSame(['Conversation illisible'], $this->titlesListed());

            $page = $this->browser->request('GET', '/assistant/', ['conversation' => $said->id]);
            self::assertSame(200, $this->statusCode());
            self::assertStringContainsString(ConversationMessage::UNREADABLE, $page->text());
            self::assertStringNotContainsString('v1:', $page->html());
            self::assertCount(0, $page->filter('[data-synapse-chat-target="error"]:not([hidden]) [data-synapse-chat-target="retry"]:not([hidden])'), 'une question illisible ne se rejoue pas');
        } finally {
            AccountCipher::$root = AccountCipher::ROOT;
        }
    }

    public function testSeveralThreadsGoToTheTrashAtOnceButOnlyThePersonsOwnAndWithTheFormToken(): void
    {
        $first = $this->thread('anne', 'Premier');
        $second = $this->thread('anne', 'Second');
        $kept = $this->thread('anne', 'Gardé');
        $paul = $this->thread('paul', 'De Paul');

        $this->browser->request('POST', '/assistant/conversations/corbeille', ['_token' => 'faux', 'ids' => [$first->id]]);
        self::assertSame(404, $this->statusCode(), 'sans le jeton du formulaire, rien ne part');

        $this->browser->request('POST', '/assistant/conversations/corbeille', ['_token' => $this->token(), 'ids' => [$first->id, $second->id, $paul->id], 'q' => 'e']);
        self::assertSame(303, $this->statusCode());
        self::assertSame('/assistant/conversations?q=e&supprimees=2', $this->browser->getInternalResponse()->getHeader('Location'), 'retour à la même recherche, avec le compte');

        self::assertNotNull($this->chat()->find($first->id, 'anne')?->trashedAt);
        self::assertNotNull($this->chat()->find($second->id, 'anne')?->trashedAt);
        self::assertNull($this->chat()->find($kept->id, 'anne')?->trashedAt);
        self::assertNull($this->chat()->find($paul->id, 'paul')?->trashedAt, 'le fil d\'un autre ne bouge pas');

        $this->browser->request('GET', '/assistant/conversations', ['supprimees' => 2]);
        self::assertStringContainsString('2 conversations mises à la corbeille.', $this->content());
        self::assertSame(['Gardé'], $this->titlesListed());
    }

    public function testASubjectThePersonCannotTalkAboutIsNotFound(): void
    {
        $this->browser->request('GET', '/assistant/', ['subject' => TestChatSetup::CLOSED]);

        self::assertSame(404, $this->statusCode());
    }

    public function testEverythingThatWritesAsksForTheFormToken(): void
    {
        $thread = $this->thread('anne', 'Mon fil');

        $this->browser->request('POST', '/assistant/messages', ['_token' => 'faux', 'message' => 'Bonjour']);
        self::assertSame(403, $this->statusCode());
        self::assertSame(ChatController::EXPIRED, $this->refusal());

        $this->browser->request('POST', '/assistant/'.$thread->id.'/corbeille', ['_token' => 'faux']);
        self::assertSame(404, $this->statusCode());
        self::assertNull($this->chat()->find($thread->id, 'anne')?->trashedAt);
    }

    public function testAMessageOpensAThreadAndItsAnswerArrivesLive(): void
    {
        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'subject' => 'projet:1', 'message' => 'Salut']);

        self::assertSame(200, $this->statusCode());
        self::assertStringStartsWith('text/event-stream', (string) $this->browser->getResponse()->headers->get('Content-Type'));
        $id = (string) $this->browser->getResponse()->headers->get('Synapse-Conversation');
        self::assertStringContainsString("event: text\ndata: {\"text\":\"Bonjour\"}", $this->content());
        self::assertStringContainsString('"html":"<p>Bonjour</p>\n"', $this->content(), 'la fin porte le texte mis en forme par le serveur');

        $kept = $this->chat()->find($id, 'anne');
        self::assertNotNull($kept);
        self::assertSame('projet:1', $kept->subject);
        self::assertSame('Salut', $kept->title);
        self::assertCount(2, $this->chat()->messages($kept));
    }

    #[DataProvider('endsOfWork')]
    public function testTheTitleOfAThreadIsWrittenByAModelOnceTheWorkThatAnsweredEnds(object $event, ?string $name = null): void
    {
        $this->kernel->shutdown();
        $this->boot(['title_purpose' => 'sorting']);
        $thread = $this->chat()->open(TestPurpose::Chat, 'anne');
        iterator_to_array($this->chat()->say($thread, 'Salut'), false);
        self::assertSame(['Salut', TitleSource::Message], $this->titleOf($thread), 'la réponse n\'attend pas');

        $this->service('event_dispatcher', EventDispatcherInterface::class)->dispatch($event, $name);

        self::assertSame(['Bonjour', TitleSource::Model], $this->titleOf($thread), 'le modèle d\'essai répond toujours « Bonjour »');
        $this->browser->request('GET', '/assistant/');
        self::assertStringContainsString('>Bonjour<', (string) preg_replace('/\s*([<>])\s*/', '$1', $this->content()), 'la page suivante le montre');
    }

    /**
     * @return iterable<string, array{0: object, 1?: string}>
     */
    public static function endsOfWork(): iterable
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };

        yield 'une page envoyée' => [new TerminateEvent($kernel, new Request(), new Response()), KernelEvents::TERMINATE];
        yield 'une commande finie' => [new ConsoleTerminateEvent(new Command('app:contact'), new ArrayInput([]), new NullOutput(), 0), ConsoleEvents::TERMINATE];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAWorkerWritesTheTitleOnlyOnceItsMessageIsAcknowledgedSoItIsNeverHandledAgain(bool $failing): void
    {
        $this->kernel->shutdown();
        $this->boot(['title_purpose' => 'sorting']);
        $thread = $this->chat()->open(TestPurpose::Chat, 'anne');
        $receiver = new WatchedReceiver(fn (): array => $this->titleOf($thread));
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([\stdClass::class => [function () use ($thread, $failing): void {
            iterator_to_array($this->chat()->say($thread, 'Salut'), false);

            if ($failing) {
                throw new \RuntimeException('panne');
            }
        }]]))]);

        new Worker(['async' => $receiver], $bus, $this->service('event_dispatcher', EventDispatcherInterface::class))->run(['stop_when_empty' => true, 'sleep' => 0]);

        self::assertSame([['Salut', TitleSource::Message]], $receiver->seen, 'le message est rendu avant que le modèle écrive le titre');
        self::assertSame(['Bonjour', TitleSource::Model], $this->titleOf($thread));
    }

    public function testWithoutATitlePurposeAThreadKeepsItsFirstMessageAsItsTitleAndNothingElseLeaves(): void
    {
        $thread = $this->chat()->open(TestPurpose::Chat, 'anne');
        iterator_to_array($this->chat()->say($thread, 'Salut'), false);
        $this->service('event_dispatcher', EventDispatcherInterface::class)->dispatch(new ConsoleTerminateEvent(new Command('app:contact'), new ArrayInput([]), new NullOutput(), 0), ConsoleEvents::TERMINATE);

        self::assertSame(['Salut', TitleSource::Message], $this->titleOf($thread));
        self::assertSame(1, $this->service('test.call_log', CallLog::class)->count(new CallQuery()), 'la réponse, et rien d\'autre');
    }

    public function testAMessageSaidAtTheMicrophoneIsKeptAsDictated(): void
    {
        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'message' => 'Rappelle-moi le pain', 'spoken' => '1']);
        self::assertSame(200, $this->statusCode());
        $kept = $this->chat()->find((string) $this->browser->getResponse()->headers->get('Synapse-Conversation'), 'anne') ?? throw new \LogicException();

        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'conversation' => $kept->id, 'message' => 'Merci']);
        self::assertSame([true, false, false, false], array_map(static fn (ConversationMessage $message): bool => $message->dictated(), $this->chat()->messages($kept)));
    }

    public function testWithAnAnswerQueueTheWindowKeepsTheMessageHandsTheAnswerOverAndFollowsTheThreadLive(): void
    {
        $this->kernel->shutdown();
        $this->boot(['answer_queue' => 'messenger']);

        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'message' => 'Salut']);

        self::assertSame(200, $this->statusCode());
        self::assertTrue($this->chat()->answersLater(), 'la réponse passe par la file : sans transport, Messenger la donne aussitôt');
        self::assertStringContainsString("event: text\ndata: {\"text\":\"Bonjour\"}", $this->content());
        self::assertStringContainsString('"html":"<p>Bonjour</p>\n"', $this->content());
        $kept = $this->chat()->find((string) $this->browser->getResponse()->headers->get('Synapse-Conversation'), 'anne');
        self::assertNotNull($kept);
        self::assertCount(2, $this->chat()->messages($kept), 'le message et la réponse, écrite par le gestionnaire du message');
        self::assertNull($kept->doing);
    }

    public function testAThreadIsAnsweredOnlyOnItsOwnSubject(): void
    {
        $thread = $this->thread('anne', 'Sur le projet', 'projet:1');

        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'subject' => 'projet:2', 'conversation' => $thread->id, 'message' => 'Salut']);

        self::assertSame(404, $this->statusCode());
    }

    public function testOnlyImagesAndPdfCanBeAttached(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'synapse');
        file_put_contents($file, 'une note');

        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'message' => 'Voici'], ['files' => [new UploadedFile($file, 'note.txt', 'text/plain', null, true)]]);

        self::assertSame(422, $this->statusCode());
        self::assertSame(ChatController::NOT_ACCEPTED, $this->refusal());
    }

    public function testAnAttachedImageIsShownAsAThumbnailServedOnlyToTheOwnerOfItsThread(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'synapse');
        file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true));

        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'message' => 'Une photo'], ['files' => [new UploadedFile($file, 'rouge.png', 'image/png', null, true)]]);
        self::assertSame(200, $this->statusCode());
        $id = (string) $this->browser->getResponse()->headers->get('Synapse-Conversation');

        $this->browser->request('GET', '/assistant/fil', ['conversation' => $id]);
        $item = $this->browser->getCrawler()->filter('[data-role="user"] .app-chat-files li');
        self::assertCount(1, $item);
        self::assertSame('rouge.png', $item->filter('img')->attr('alt'), 'la vignette se nomme par le nom du fichier');
        $url = (string) $item->filter('img')->attr('src');
        self::assertSame($item->filter('a')->attr('href').'?vignette=1', $url, 'la miniature demande la petite copie et ouvre l\'image');

        $this->browser->request('GET', $url);
        self::assertSame(200, $this->statusCode());
        self::assertSame('image/png', $this->browser->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('no-cache', (string) $this->browser->getResponse()->headers->get('Cache-Control'), 'le navigateur redemande le fichier, qui ne se rouvre donc plus une fois effacé');
        self::assertStringNotContainsString('3600', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringStartsWith('sandbox', (string) $this->browser->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringStartsWith("\x89PNG", $this->content());
        $this->browser->request('GET', $url, server: ['HTTP_IF_NONE_MATCH' => (string) $this->browser->getResponse()->headers->get('ETag')]);
        self::assertSame(304, $this->statusCode(), 'sans le renvoyer quand il n\'a pas changé');

        $this->chat()->trash($this->chat()->find($id, 'anne') ?? self::fail('le fil existe'));
        $this->browser->request('GET', $url);
        self::assertSame(404, $this->statusCode(), 'un fil à la corbeille ne montre plus ses fichiers');

        $paul = $this->thread('paul', 'Fil de Paul');
        $this->browser->request('GET', str_replace($id, $paul->id, $url));
        self::assertSame(404, $this->statusCode(), 'ni un fil qui n\'est pas le sien');
    }

    public function testAGestureWaitingForApprovalIsShownWithItsChoices(): void
    {
        $thread = $this->waiting();

        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);

        $card = $this->browser->getCrawler()->filter('.app-chat-thread > [data-gesture]');
        self::assertCount(1, $card);
        self::assertSame('call-1', $card->attr('data-gesture'));
        self::assertStringContainsString('Supprimer la note 4.', $card->text());
    }

    public function testADecisionThatLeavesAGestureUndecidedIsRefusedBeforeAnythingStarts(): void
    {
        $thread = $this->waiting();

        $this->browser->request('POST', '/assistant/'.$thread->id.'/decision', ['_token' => $this->token(), 'decisions' => ['autre' => '1']]);

        self::assertSame(409, $this->statusCode());
        self::assertSame(ChatController::NOTHING_WAITING, $this->refusal());
        self::assertNotNull($this->chat()->find($thread->id, 'anne')?->paused, 'le geste attend toujours');
    }

    public function testRenamingAndTrashingGoBackToThePageTheFormCameFrom(): void
    {
        $thread = $this->thread('anne', 'Ancien nom');

        $this->browser->request('POST', '/assistant/'.$thread->id.'/nom', ['_token' => $this->token(), 'title' => 'Nouveau nom', 'back' => '/fiche/4']);
        self::assertTrue($this->browser->getResponse()->isRedirect('/fiche/4'));
        self::assertSame('Nouveau nom', $this->chat()->find($thread->id, 'anne')?->title);

        $this->browser->request('POST', '/assistant/'.$thread->id.'/corbeille', ['_token' => $this->token(), 'back' => '//ailleurs.example']);
        self::assertTrue($this->browser->getResponse()->isRedirect('/assistant/'), 'une adresse d\'un autre site n\'est pas suivie');
        self::assertNotNull($this->chat()->find($thread->id, 'anne')?->trashedAt);

        foreach (['/\\ailleurs.example', "/\t/ailleurs.example", "/fiche\r\nSet-Cookie: x", 'https://ailleurs.example'] as $elsewhere) {
            $this->browser->request('POST', '/assistant/'.$thread->id.'/nom', ['_token' => $this->token(), 'title' => 'Nom', 'back' => $elsewhere]);
            self::assertStringStartsWith('/assistant/', (string) $this->browser->getResponse()->headers->get('Location'), json_encode($elsewhere) ?: '');
        }
    }

    public function testAnAnswerThatNeverCameCanBeRetriedFromThePageOnceItsMessageWasKept(): void
    {
        $thread = $this->thread('anne', 'Sans réponse');
        $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Salut']]], new \DateTimeImmutable()),
        ]);

        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-synapse-chat-target="error"]:not([hidden]) [data-synapse-chat-target="retry"]:not([hidden])'), 'la réponse manquée se propose à refaire');

        $this->browser->request('POST', '/assistant/'.$thread->id.'/relance', ['_token' => $this->token()]);
        self::assertStringContainsString("event: text\ndata: {\"text\":\"Bonjour\"}", $this->content());
        self::assertCount(2, $this->chat()->messages($thread));

        $this->browser->request('POST', '/assistant/'.$thread->id.'/relance', ['_token' => $this->token()]);
        self::assertSame(409, $this->statusCode(), 'une réponse arrivée ne se refait pas');
        self::assertSame(ChatController::NOTHING_TO_RETRY, $this->refusal());

        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-synapse-chat-target="error"]:not([hidden])'));
    }

    public function testAStopIsTakenOnlyWhileAnAnswerIsRunningAndOnlyInThePersonsOwnThread(): void
    {
        $thread = $this->thread('anne', 'En cours');
        $paul = $this->thread('paul', 'De Paul');

        $this->browser->request('POST', '/assistant/'.$thread->id.'/arret', ['_token' => $this->token()]);
        self::assertSame(204, $this->statusCode(), 'rien ne se fait : rien à arrêter');

        $this->service('test.conversations', Conversations::class)->update($thread->doing(Step::THINKING, new \DateTimeImmutable()));
        $this->browser->request('POST', '/assistant/'.$thread->id.'/arret', ['_token' => $this->token()]);
        self::assertSame(202, $this->statusCode());
        self::assertSame(Chat::STOPPING, $this->chat()->find($thread->id, 'anne')?->doing);

        $this->browser->request('POST', '/assistant/'.$paul->id.'/arret', ['_token' => $this->token()]);
        self::assertSame(404, $this->statusCode());
        $this->browser->request('POST', '/assistant/'.$thread->id.'/arret', ['_token' => 'faux']);
        self::assertSame(403, $this->statusCode());
    }

    public function testAThreadWithAnUnreadAnswerWearsABadgeUntilThePersonOpensIt(): void
    {
        $waiting = $this->thread('anne', 'Réponse en attente');
        $open = $this->thread('anne', 'Déjà ouvert');
        $conversations = $this->service('test.conversations', Conversations::class);
        $conversations->update($waiting->unread(new \DateTimeImmutable()));
        $conversations->update($open->unread(new \DateTimeImmutable('-1 hour')));

        $this->browser->request('GET', '/assistant/', ['conversation' => $open->id]);
        $crawler = $this->browser->getCrawler();
        self::assertGreaterThan(0, $crawler->filter('[data-conversation="'.$waiting->id.'"] [data-synapse-part="unread"]')->count(), 'le fil en attente porte la pastille');
        self::assertCount(0, $crawler->filter('[data-conversation="'.$open->id.'"] [data-synapse-part="unread"]'), 'le fil ouvert n\'en porte pas');
        self::assertNull($this->chat()->find($open->id, 'anne')?->unreadSince, 'ouvrir le fil vaut lecture');

        $this->browser->request('GET', '/assistant/', ['conversation' => $waiting->id]);
        $this->browser->request('GET', '/assistant/', ['conversation' => $open->id]);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-synapse-part="unread"]'));
    }

    public function testAThreadStillBeingAnsweredShowsItsStepAndOneLongGoneDoesNot(): void
    {
        $thread = $this->thread('anne', 'En cours');
        $conversations = $this->service('test.conversations', Conversations::class);

        $conversations->update($thread->doing('Je regarde la fiche', new \DateTimeImmutable()));
        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        self::assertSame('Je regarde la fiche', trim($this->browser->getCrawler()->filter('[data-synapse-chat-target="step"]:not([hidden]) [data-synapse-chat-target="stepLabel"]')->text()));

        $conversations->update($thread->doing('Je regarde la fiche', new \DateTimeImmutable('-1 hour')));
        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-synapse-chat-target="step"]:not([hidden])'), 'son processus a disparu : la page ne l\'attend pas');
    }

    public function testEachAnswerShowsTheToolsCalledToMakeItAndWhichOnesFailed(): void
    {
        $thread = $this->thread('anne', 'Avec outils');
        $at = new \DateTimeImmutable();
        $call = static fn (string $id): array => ['id' => $id, 'name' => 'look_up', 'arguments' => ['name' => 'Paul'], 'signature' => null];
        $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Lis mes pièces']]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 1, MessageRole::Assistant, ['text' => '', 'calls' => [$call('c1'), $call('c2')]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2, MessageRole::Tool, ['call' => $call('c1'), 'result' => 'Fiche de Paul'], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 3, MessageRole::Tool, ['call' => $call('c2'), 'result' => ToolFailure::toldFor('look_up', new \RuntimeException('SQLSTATE secret'))], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 4, MessageRole::Assistant, ['text' => 'J\'en ai lu une.', 'calls' => []], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 5, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Merci']]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 6, MessageRole::Assistant, ['text' => 'De rien.', 'calls' => []], $at),
        ]);

        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        $traces = $this->browser->getCrawler()->filter('.app-chat-trace');

        self::assertCount(1, $traces, 'une réponse faite sans outil n\'a pas de bilan');
        self::assertSame('2 outils utilisés · 1 a échoué', trim($traces->filter('summary')->text()));
        self::assertSame(['Je regarde la fiche', 'Je regarde la fiche a échoué'], $traces->filter('li')->each(static fn ($line): string => trim(preg_replace('/\s+/', ' ', $line->text()) ?? '')));
        self::assertStringNotContainsString('SQLSTATE', $this->content());
    }

    public function testAnAnswerListsThePagesFoundOnTheWebOpeningApartAndNeverAnUnsafeAddress(): void
    {
        $thread = $this->thread('anne', 'Avec recherche');
        $at = new \DateTimeImmutable();
        $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Quel temps demain ?']]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 1, MessageRole::Assistant, ['text' => 'Il fera beau.', 'calls' => [], 'sources' => [
                ['url' => 'https://meteo.exemple.fr/demain', 'title' => 'Météo de demain'],
                ['url' => 'javascript:alert(1)', 'title' => 'Piège'],
                ['url' => 'https://pluie.exemple.fr/', 'title' => 'Pluie'],
            ]], $at),
        ]);

        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        $sources = $this->browser->getCrawler()->filter('[data-slot="sources"]');

        self::assertSame('2 sources', trim($sources->filter('summary')->text()));
        self::assertSame(['https://meteo.exemple.fr/demain', 'https://pluie.exemple.fr/'], $sources->filter('a')->each(static fn ($link): string => (string) $link->attr('href')));
        self::assertSame('noopener noreferrer nofollow', $sources->filter('a')->first()->attr('rel'));
        self::assertStringNotContainsString('javascript:', $this->content());
    }

    public function testAThreadIsExportedInMarkdownOnlyByItsOwnerAndOnlyWithWhatTheScreenShows(): void
    {
        $thread = $this->thread('anne', 'Météo : la suite ?');
        $at = new \DateTimeImmutable();
        $call = ['id' => 'c1', 'name' => 'look_up', 'arguments' => ['name' => 'Paul'], 'signature' => null];
        $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Quel temps demain ?']]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 1, MessageRole::Assistant, ['text' => '', 'calls' => [$call]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2, MessageRole::Tool, ['call' => $call, 'result' => 'Fiche secrète de Paul'], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 3, MessageRole::Assistant, ['text' => 'Il fera **beau**.', 'calls' => [], 'sources' => [['url' => 'https://meteo.exemple.fr/', 'title' => 'Météo [demain]']]], $at),
        ]);

        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        $link = $this->browser->getCrawler()->filter('a[download]');
        self::assertSame('Exporter en Markdown', trim($link->text()));

        $this->browser->request('GET', (string) $link->attr('href'));
        $response = $this->browser->getResponse();
        $markdown = (string) $response->getContent();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/markdown', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment; filename=meteo-la-suite.md', (string) $response->headers->get('Content-Disposition'));
        self::assertStringStartsWith("# Météo : la suite ?\n", $markdown);
        self::assertStringContainsString('## Vous — ', $markdown);
        self::assertStringContainsString('Quel temps demain ?', $markdown);
        self::assertStringContainsString('Il fera **beau**.', $markdown);
        self::assertStringContainsString('- [Météo \\[demain\\]](<https://meteo.exemple.fr/>)', $markdown);
        self::assertStringNotContainsString('Fiche secrète', $markdown, 'le détail des outils ne sort pas');

        $paul = $this->thread('paul', 'Fil de Paul');
        $this->browser->request('GET', '/assistant/'.$paul->id.'/export');
        self::assertSame(404, $this->statusCode(), 'le fil d\'une autre personne est introuvable');
    }

    public function testATextWrittenBeforeAQuestionInTheSameTurnIsKeptWhenTheAnswerEndsLive(): void
    {
        $thread = $this->thread('anne', 'Un devis');
        $at = new \DateTimeImmutable();
        $call = ['id' => 'c1', 'name' => 'ask_person', 'arguments' => ['question' => 'Combien d\'heures ?', 'choices' => ['Une', 'Deux']], 'signature' => null];
        $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Fais le devis']]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 1, MessageRole::Assistant, ['text' => 'Le devis fait 174 €.', 'calls' => [$call]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2, MessageRole::Tool, ['call' => $call, 'result' => 'Question posée.'], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 3, MessageRole::Assistant, ['text' => 'Combien d\'heures ?', 'calls' => []], $at),
        ]);
        $screen = $this->service('test.chat_screen', ChatScreen::class);
        $kept = $this->chat()->find($thread->id, 'anne') ?? throw new \LogicException();

        self::assertSame(['Le devis fait 174 €.'], array_map(static fn (Bubble $bubble): string => $bubble->text, $screen->earlierAnswers($kept)));
        self::assertSame('Combien d\'heures ?', $screen->lastAnswer($kept)?->text);
    }

    public function testAnImageTheAssistantDrewShowsInItsAnswerSayingItIsMadeByAnAiAndOnlyFromAnAddressAPageMayShow(): void
    {
        $thread = $this->thread('anne', 'Un dessin');
        $at = new \DateTimeImmutable();
        $draw = static fn (string $id): array => ['id' => $id, 'name' => KeptImage::TOOL, 'arguments' => ['prompt' => 'Un phare'], 'signature' => null];
        $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Dessine un phare']]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 1, MessageRole::Assistant, ['text' => '', 'calls' => [$draw('c1'), $draw('c2'), $draw('c3')]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2, MessageRole::Tool, ['call' => $draw('c1'), 'result' => KeptImage::told('/images/phare.png')], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 3, MessageRole::Tool, ['call' => $draw('c2'), 'result' => KeptImage::told('//ailleurs.example/x.png')], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 4, MessageRole::Tool, ['call' => $draw('c3'), 'result' => KeptImage::told('javascript:alert(1)')], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 5, MessageRole::Assistant, ['text' => 'Voici un phare.', 'calls' => []], $at),
        ]);

        $this->browser->request('GET', '/assistant/fil', ['conversation' => $thread->id]);
        $drawn = $this->browser->getCrawler()->filter('.app-chat-turn .synapse-made');

        self::assertCount(1, $drawn, 'une adresse d\'un autre site, ou qui n\'en est pas une, ne se montre pas');
        self::assertSame('/images/phare.png', $drawn->filter('img')->attr('src'));
        self::assertSame(KeptImage::MENTION, $drawn->filter('img')->attr('alt'));
        self::assertSame(KeptImage::MENTION, trim($drawn->filter('.synapse-made-mention')->text()), 'la mention se lit sous l\'image');
        self::assertStringContainsString('Voici un phare.', $drawn->closest('.app-chat-turn')?->text() ?? '', 'l\'image se range dans la réponse qui suit son dessin');
        self::assertSame('https://images.example/a.png', KeptImage::addressIn(KeptImage::told('https://images.example/a.png')));
        self::assertNull(KeptImage::addressIn(KeptImage::told('http://images.example/a.png')), 'une adresse sans chiffrement ne se montre pas');
    }

    public function testACalculationOpensOnItsProgramAndItsResultWithTheFilesItMade(): void
    {
        $thread = $this->thread('anne', 'Un calcul');
        $at = new \DateTimeImmutable();
        $call = ['id' => 'c1', 'name' => CodeSandbox::TOOL, 'arguments' => ['code' => 'print("<b>12</b>")'], 'signature' => null];
        $file = static fn (string $type, string $format, string $name, string $bytes): array => ['type' => $type, 'format' => $format, 'name' => $name, 'data' => base64_encode($bytes)];
        $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Combien ?']]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 1, MessageRole::Assistant, ['text' => '', 'calls' => [$call]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2, MessageRole::Tool, [
                'call' => $call,
                'result' => new ComputedResult('Le programme a fini.', "Affiché :\n<b>12</b>", outside: true)->told(),
                'parts' => [$file('image', 'image/png', 'graphique.png', "\x89PNG"), $file('image', 'image/svg+xml', 'dessin.svg', '<svg/>'), $file('file', 'text/html', 'page.html', '<script>alert(1)</script>')],
            ], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 3, MessageRole::Assistant, ['text' => 'Cela fait 12.', 'calls' => []], $at),
        ]);

        $this->browser->request('GET', '/assistant/fil', ['conversation' => $thread->id]);
        $turn = $this->browser->getCrawler()->filter('.app-chat-turn[data-role="assistant"]')->reduce(static fn ($one): bool => str_contains($one->text(), 'Cela fait 12.'));

        self::assertSame('Calcul en Python', trim($turn->filter('.synapse-run > summary')->text()));
        self::assertSame(['print("<b>12</b>")', "Le programme a fini.\n\nAffiché :\n<b>12</b>"], $turn->filter('.synapse-run-text')->each(static fn ($text): string => trim($text->text(null, false))), 'le résultat se lit sans le cadre donné au modèle, et rien ne s\'y exécute');
        self::assertCount(0, $turn->filter('.app-chat-trace:not(.synapse-run)'), 'un calcul ne se compte pas en plus parmi les autres outils');

        $image = $turn->filter('.synapse-made img');
        self::assertSame(['graphique.png'], $image->each(static fn ($one): ?string => $one->attr('alt')), 'un dessin SVG se télécharge, il ne s\'affiche pas');
        self::assertSame(['dessin.svg', 'page.html'], $turn->filter('.app-chat-file')->each(static fn ($one): string => trim($one->text())));

        $this->browser->request('GET', (string) $image->attr('src'));
        self::assertSame("\x89PNG", $this->content());

        $this->browser->request('GET', (string) $turn->filter('.app-chat-file')->last()->attr('href'));
        self::assertSame('application/octet-stream', $this->browser->getResponse()->headers->get('Content-Type'), 'une page produite ne s\'ouvre pas chez la personne');
        self::assertStringStartsWith('attachment', (string) $this->browser->getResponse()->headers->get('Content-Disposition'));

        $this->browser->request('GET', '/api/assistant/fils/'.$thread->id, server: ['HTTP_SYNAPSE_CONTRACT' => '1']);
        $said = json_decode($this->content(), true)['messages'][1];
        self::assertSame([['label' => 'Calcul en Python', 'state' => 'done', 'code' => 'print("<b>12</b>")', 'result' => "Le programme a fini.\n\nAffiché :\n<b>12</b>"]], $said['trace'], 'une application qui dessine ses écrans lit la même chose');
        self::assertSame([['graphique.png', true], ['dessin.svg', false], ['page.html', false]], array_map(static fn (array $one): array => [$one['name'], $one['image']], $said['files']));
        $this->browser->request('GET', $said['files'][0]['url'], server: ['HTTP_SYNAPSE_CONTRACT' => '1']);
        self::assertSame("\x89PNG", $this->content());
    }

    public function testAReadPageShowsItsStepsItsImageAndItsLinkOnTheScreenAndInTheApi(): void
    {
        $thread = $this->thread('anne', 'Des horaires');
        $at = new \DateTimeImmutable();
        $kept = function (string $url, array $parts) use ($thread, $at): void {
            $call = ['id' => 'c1', 'name' => WebBrowser::TOOL, 'arguments' => [], 'signature' => null];
            $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
                new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Ouvert ?']]], $at),
                new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 1, MessageRole::Assistant, ['text' => '', 'calls' => [$call]], $at),
                new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2, MessageRole::Tool, ['call' => $call, 'result' => 'Lu.', 'parts' => $parts, 'page' => ['steps' => ['Ouvre atelier.exemple.fr', 'Choisit « <img src=x onerror=alert(1)> »'], 'url' => $url, 'title' => 'Horaires <script>alert(1)</script>']], $at),
                new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 3, MessageRole::Assistant, ['text' => 'Ouvert.', 'calls' => []], $at),
            ]);
        };
        $turn = function () use ($thread): Crawler {
            $this->browser->request('GET', '/assistant/fil', ['conversation' => $thread->id]);

            return $this->browser->getCrawler()->filter('.app-chat-turn[data-role="assistant"]')->reduce(static fn ($one): bool => str_contains($one->text(), 'Ouvert.'));
        };
        $kept('https://atelier.exemple.fr/horaires', [['type' => 'image', 'format' => 'image/jpeg', 'name' => 'atelier.exemple.fr.jpg', 'data' => base64_encode("\xFF\xD8\xFF")]]);
        $shown = $turn();

        self::assertSame('Lecture d\'une page web · Horaires alert(1)', trim($shown->filter('.synapse-page > summary')->text()));
        self::assertSame(['Ouvre atelier.exemple.fr', 'Choisit « <img src=x onerror=alert(1)> »'], $shown->filter('.synapse-page li')->each(static fn ($step): string => $step->text()), 'les mots de la page se lisent en texte, rien ne s\'y exécute');
        self::assertCount(1, $shown->filter('img'), 'l\'image est dans la carte, et n\'est pas répétée sous la réponse');
        self::assertCount(0, $shown->filter('.app-chat-trace:not(.synapse-page)'));
        $link = $shown->filter('.synapse-page-link a');
        self::assertSame(['Ouvrir la page (atelier.exemple.fr)', 'https://atelier.exemple.fr/horaires', 'noopener noreferrer nofollow'], [$link->text(), $link->attr('href'), $link->attr('rel')]);
        self::assertSame($shown->filter('.synapse-page img')->attr('src'), $shown->filter('.synapse-page .synapse-tile-link')->attr('href'), 'l\'image s\'agrandit');
        $this->browser->request('GET', (string) $shown->filter('.synapse-page img')->attr('src'));
        self::assertStringStartsWith("\xFF\xD8\xFF", $this->content());

        $this->browser->request('GET', '/api/assistant/fils/'.$thread->id, server: ['HTTP_SYNAPSE_CONTRACT' => '1']);
        $said = json_decode($this->content(), true)['messages'][1];
        self::assertSame([], $said['files']);
        self::assertSame(['label' => WebBrowser::STEP, 'state' => 'done'], array_diff_key($said['trace'][0], ['page' => true]));
        self::assertSame([['Ouvre atelier.exemple.fr', 'Choisit « <img src=x onerror=alert(1)> »'], 'https://atelier.exemple.fr/horaires', 'Horaires alert(1)'], [$said['trace'][0]['page']['steps'], $said['trace'][0]['page']['url'], $said['trace'][0]['page']['title']], 'une application qui dessine ses écrans lit la même chose');
        $this->browser->request('GET', $said['trace'][0]['page']['image']['url'], server: ['HTTP_SYNAPSE_CONTRACT' => '1']);
        self::assertSame("\xFF\xD8\xFF", $this->content());

        $kept('javascript:alert(1)', []);
        $shown = $turn();
        self::assertCount(1, $shown->filter('.synapse-page'));
        self::assertCount(0, $shown->filter('.synapse-page a, .synapse-page img'), 'une adresse qui n\'est pas celle d\'une page publique ne s\'ouvre pas');
    }

    public function testAThreadNotYetStartedSaysWhatTheAssistantCanDoHereAndOffersTheOpeningsTheApplicationGives(): void
    {
        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        $buttons = $this->browser->getCrawler()->filter('.app-chat-suggestions button');

        self::assertSame(['Mes rendez-vous', 'Un devis'], $buttons->each(static fn ($button): string => trim($button->text())));
        self::assertSame('Quels sont mes rendez-vous de la semaine ?', $buttons->first()->attr('data-synapse-chat-text-param'));
        self::assertSame(['Lire votre agenda', 'Préparer un devis'], $this->browser->getCrawler()->filter('.synapse-abilities li')->each(static fn ($line): string => trim($line->text())), 'la discussion dit ce que l\'assistant peut faire ici');

        $this->browser->request('GET', '/assistant/', ['subject' => 'projet:1', 'fresh' => 1]);
        self::assertCount(0, $this->browser->getCrawler()->filter('.app-chat-suggestions'), 'ce sujet n\'a pas de pistes');
    }

    public function testEachPersonSwitchesOffForHerselfOnlyAFeatureLeftToHerChoice(): void
    {
        $this->service('test.editor', SettingsEditor::class)->save(['features' => ['openings' => 'choice']] + SynapseTestKernel::settings(), 'compte-7');
        $setup = $this->service(TestChatSetup::class, TestChatSetup::class);

        $this->browser->request('GET', '/assistant/fonctions');
        $switches = $this->browser->getCrawler()->filter('.app-check[data-variant="switch"]');
        self::assertSame(['Pistes pour commencer'], $switches->each(static fn ($switch): string => trim($switch->text())), 'une option toujours activée n\'a pas d\'interrupteur');
        self::assertNotNull($switches->filter('input')->attr('checked'), 'gardée tant qu\'elle ne l\'a pas coupée');

        $this->browser->request('POST', '/assistant/fonctions', ['_token' => 'faux']);
        self::assertSame(403, $this->statusCode());

        $token = (string) $this->browser->request('GET', '/assistant/fonctions')->filter('input[name="_token"]')->attr('value');
        $this->browser->request('POST', '/assistant/fonctions', ['_token' => $token]);
        self::assertSame(302, $this->statusCode());

        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        self::assertCount(0, $this->browser->getCrawler()->filter('.app-chat-suggestions'), 'coupée pour elle');

        $setup->account = 'paul';
        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        self::assertCount(2, $this->browser->getCrawler()->filter('.app-chat-suggestions button'), 'son choix ne vaut que pour elle');

        $this->service('test.editor', SettingsEditor::class)->save(['features' => ['openings' => 'off']] + SynapseTestKernel::settings(), 'compte-7');
        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        self::assertCount(0, $this->browser->getCrawler()->filter('.app-chat-suggestions'), 'désactivée : pour personne');
        $this->browser->request('GET', '/assistant/fonctions');
        self::assertStringContainsString('Rien à régler ici', $this->content());
    }

    public function testOnlyAFeatureTheApplicationOffersIsSetOnScreen(): void
    {
        $this->service('test.editor', SettingsEditor::class)->save(['features' => ['openings' => 'choice', 'voice' => 'choice', 'memory' => 'choice']] + SynapseTestKernel::settings(), 'compte-7');

        $this->browser->request('GET', '/assistant/fonctions');
        self::assertSame(['Pistes pour commencer'], $this->browser->getCrawler()->filter('.app-check[data-variant="switch"]')->each(static fn ($switch): string => trim($switch->text())), 'ni la voix ni la mémoire : l\'application ne les offre pas');
    }

    public function testTheSidebarMarksTheCurrentPageOnEveryAssistantPage(): void
    {
        $stack = $this->service('test.request_stack', RequestStack::class);
        $twig = $this->service('test.twig', Environment::class);
        $render = static fn (): string => $twig->createTemplate("{{ include('@Synapse/navigation/_sidebar.html.twig', {application_label: 'Atelier', application_items: [{label: 'Réparations', href: '/reparations', current: false}], offers: {memory: true, initiatives: true, admin: true}}) }}")->render();
        $current = static function (string $html): array {
            preg_match_all('#<a class="app-nav-item" href="[^"]*" aria-current="page"><span class="app-nav-label">([^<]*)</span>#', $html, $found);

            return $found[1];
        };

        foreach (['synapse_chat' => 'Conversation', 'synapse_chat_memory' => 'Mémoire', 'synapse_chat_features' => 'Mes options', 'synapse_chat_initiatives' => 'Initiatives', 'synapse_chat_usage' => 'Ma consommation', 'synapse_admin_calls' => 'Suivi de l\'IA'] as $route => $label) {
            $stack->push(new Request(attributes: ['_route' => $route]));
            $html = $render();
            $stack->pop();

            self::assertSame([$label], $current($html), 'une seule entrée porte la marque de la page courante : '.$route);
        }

        self::assertStringContainsString('Mon assistant', $html);
        self::assertStringContainsString('Administration', $html);
    }

    public function testEachThreadKeepsThePaceItsPersonChoseAndHerNextThreadStartsWithIt(): void
    {
        $paces = ['rapide' => ['label' => 'Rapide', 'role' => 'light'], 'precise' => ['label' => 'Précise', 'role' => 'strong']];
        $this->service('test.editor', SettingsEditor::class)->save(['paces' => $paces] + SynapseTestKernel::settings(), 'compte-7');
        $offered = fn (): array => $this->browser->getCrawler()->filter('.synapse-pace .app-menu-item')->each(static fn ($item): string => implode(' · ', $item->filter('span')->each(static fn ($part): string => trim($part->text()))).(null === $item->filter('input[name="pace"]')->attr('checked') ? '' : ' *'));

        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        self::assertSame(['Rapide *', 'Précise'], $offered(), 'un fil neuf part sur la première allure, sans dire où vont les données quand toutes vont au même endroit');
        self::assertSame('Rapide', trim($this->browser->getCrawler()->filter('.synapse-pace summary')->text()), 'le déclencheur dit l\'allure du fil');

        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'message' => 'Salut', 'pace' => 'precise']);
        self::assertSame(200, $this->statusCode());
        $id = (string) $this->browser->getResponse()->headers->get('Synapse-Conversation');
        self::assertSame('precise', $this->chat()->find($id, 'anne')?->pace);
        self::assertSame('scripted-strong-5-5', $this->service('test.call_log', CallLog::class)->search(new CallQuery(), 1)[0]->model ?? null, 'le modèle du rôle de l\'allure a répondu');

        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'conversation' => $id, 'message' => 'Encore', 'pace' => 'inventee']);
        self::assertSame('precise', $this->chat()->find($id, 'anne')?->pace, 'une allure que les réglages ne déclarent pas ne change rien');

        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        self::assertSame(['Rapide', 'Précise *'], $offered(), 'son fil suivant reprend la dernière allure qu\'elle a choisie');

        $european = SynapseTestKernel::settings();
        $european['models']['scripted-light']['region'] = 'europe-west4';
        $this->service('test.editor', SettingsEditor::class)->save(['paces' => $paces] + $european, 'compte-7');
        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        self::assertSame(['Rapide · en Europe', 'Précise · hors d’Europe *'], $offered(), 'quand les allures n\'envoient pas les données au même endroit, chacune le dit');

        $this->service('test.editor', SettingsEditor::class)->save(['paces' => ['rapide' => $paces['rapide']]] + SynapseTestKernel::settings(), 'compte-7');
        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        self::assertCount(0, $this->browser->getCrawler()->filter('input[name="pace"]'), 'une seule allure : rien à choisir');
    }

    public function testWithoutAPurposeThatSpeaksTheWindowHasNoMicrophoneAndReadsNothingAloud(): void
    {
        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        self::assertCount(0, $this->browser->getCrawler()->filter('.synapse-mic, input[name="spoken"]'));

        $this->browser->request('POST', '/assistant/voix', ['_token' => 'faux', 'text' => 'Bonjour']);
        self::assertSame(403, $this->statusCode());

        $this->browser->request('POST', '/assistant/voix', ['_token' => $this->token(), 'text' => 'Bonjour']);
        self::assertSame(404, $this->statusCode());
    }

    public function testOnlyAFileTheApplicationOffersHereCanBeCitedAndItsBubbleLinksToTheApplication(): void
    {
        $this->kernel->shutdown();
        $this->boot(['referenced_files' => TestFiles::class]);

        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        self::assertSame(['fiche:1'], $this->browser->getCrawler()->filter('.synapse-cite [data-reference]')->each(static fn ($item): string => (string) $item->attr('data-reference')));

        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'message' => 'Lis-la', 'references' => ['fiche:2']]);
        self::assertSame(422, $this->statusCode());
        self::assertSame(ChatController::NOT_OFFERED, $this->refusal(), 'un fichier que l\'application ne propose pas ici est refusé');

        $thread = $this->thread('anne', 'Fiche');
        $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Lis-la'], ['type' => 'reference', 'reference' => 'fiche:1', 'name' => 'Fiche 1.txt', 'format' => 'text/plain']]], new \DateTimeImmutable()),
        ]);
        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        self::assertSame('/fichiers/fiche:1', $this->browser->getCrawler()->filter('[data-slot="files"] a')->attr('href'));
    }

    public function testAPersonSeesWritesAndForgetsHerNotesButNeverThoseOfAnother(): void
    {
        $this->browser->request('GET', '/assistant/memoire');
        self::assertSame(404, $this->statusCode(), 'sans la mémoire offerte, la page n\'existe pas');

        $this->kernel->shutdown();
        $this->boot(['common_tools' => ['remember']]);

        $this->browser->request('GET', '/assistant/memoire');
        $token = (string) $this->browser->getCrawler()->filter('input[name="_token"]')->first()->attr('value');
        $this->browser->request('POST', '/assistant/memoire/notes', ['_token' => $token, 'text' => '  Préfère le tutoiement.  ']);
        $this->browser->followRedirect();
        self::assertSame(['Préfère le tutoiement.'], $this->browser->getCrawler()->filter('.app-list-item p:first-child')->each(static fn ($note): string => trim($note->text())));
        $forget = (string) $this->browser->getCrawler()->filter('.app-list-item form')->attr('action');

        $this->service(TestChatSetup::class, TestChatSetup::class)->account = 'paul';
        $this->browser->request('POST', $forget, ['_token' => $token]);
        self::assertSame(404, $this->statusCode(), 'Paul n\'efface pas la note d\'Anne');
        $this->browser->request('GET', '/assistant/memoire');
        self::assertCount(0, $this->browser->getCrawler()->filter('.app-list-item'), 'ni ne la voit');

        $this->service(TestChatSetup::class, TestChatSetup::class)->account = 'anne';
        $this->browser->request('POST', $forget, ['_token' => $token]);
        $this->browser->followRedirect();
        self::assertStringContainsString('Rien n\'est retenu', $this->content());
    }

    public function testAPersonReadsWhatTheAssistantDidOnItsOwnForHerAndNeverForAnother(): void
    {
        $wake = new CommandTester(new Application($this->kernel)->find('synapse:wake'));
        $wake->execute(['--force' => true]);

        $wake->assertCommandIsSuccessful();
        self::assertStringContainsString('2 passage(s).', $wake->getDisplay());
        self::assertSame(['anne' => 'Bonjour', 'bruno' => 'Bonjour'], $this->service(TestWake::class, TestWake::class)->delivered);

        $this->browser->request('GET', '/assistant/reveils');
        self::assertSame(['Bonjour'], $this->browser->getCrawler()->filter('.app-list-item p:first-child')->each(static fn ($said): string => trim($said->text())));
        self::assertSame('A écrit', trim($this->browser->getCrawler()->filter('.app-list-item .app-badge')->text()));

        $this->service(TestChatSetup::class, TestChatSetup::class)->account = 'paul';
        $this->browser->request('GET', '/assistant/reveils');
        self::assertCount(0, $this->browser->getCrawler()->filter('.app-list-item'), 'Paul ne voit pas les passages d\'Anne');
        self::assertStringContainsString('Rien encore', $this->content());
    }

    public function testAPersonSeesTheTasksTheAssistantPostedForHerAndStopsThemButNeverThoseOfAnother(): void
    {
        $this->kernel->shutdown();
        $this->boot(['common_tools' => ['schedule_task']]);
        $tasks = $this->service('test.scheduled_tasks', ScheduledTasks::class);
        $id = Uuid::v7()->toRfc4122();
        $tasks->add(new ScheduledTask($id, 'anne', null, null, 'chat', 'Le colis', 'Regarder si le colis est arrivé.', 'P1D', new \DateTimeImmutable('+1 hour'), ScheduledTaskState::Active, new \DateTimeImmutable()));

        $this->browser->request('GET', '/assistant/consommation');
        self::assertCount(1, $this->browser->getCrawler()->filter('a[href="/assistant/reveils"]'), 'la page de consommation y mène');

        $this->browser->request('GET', '/assistant/reveils');
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString('Programmé pour vous', $this->content());
        self::assertStringContainsString('Le colis', $this->content());
        $form = $this->browser->getCrawler()->filter('form[action$="/arret"]');
        $action = (string) $form->attr('action');
        $token = (string) $form->filter('input[name="_token"]')->attr('value');

        $this->service(TestChatSetup::class, TestChatSetup::class)->account = 'paul';
        $this->browser->request('GET', '/assistant/reveils');
        self::assertStringNotContainsString('Le colis', $this->content(), 'Paul ne voit pas les tâches d\'Anne');
        $this->browser->request('POST', $action, ['_token' => $token]);
        self::assertSame(404, $this->statusCode(), 'ni ne les arrête');
        self::assertSame(ScheduledTaskState::Active, $tasks->find($id)?->state);

        $this->service(TestChatSetup::class, TestChatSetup::class)->account = 'anne';
        $this->browser->request('POST', $action, ['_token' => 'faux']);
        self::assertSame(403, $this->statusCode());
        $this->browser->request('POST', $action, ['_token' => $token]);
        $this->browser->followRedirect();
        self::assertSame(ScheduledTaskState::Stopped, $tasks->find($id)->state);
        self::assertStringContainsString('C\'est arrêté', $this->content());
    }

    public function testOneMicrophoneListensAndWritesAndOffersTheVoiceConversationOnlyWhenItIsOn(): void
    {
        $this->kernel->shutdown();
        $this->boot(['purposes' => VoicePurpose::class, 'speech_purpose' => 'speech']);

        $this->browser->request('GET', '/assistant/', ['fresh' => 1]);
        $crawler = $this->browser->getCrawler();
        self::assertCount(1, $crawler->filter('[data-synapse-chat-target="micButton"]'), 'un seul bouton de voix');
        self::assertCount(0, $crawler->filter('[data-synapse-chat-target="handsFreeButton"]'));
        self::assertSame('1', $crawler->filter('[data-synapse-chat-target="micButton"]')->attr('data-conversation'));
    }

    public function testAQuestionOfTheAssistantStaysInTheThreadAndOnlyTheLastOneOffersItsChoices(): void
    {
        $thread = $this->thread('anne', 'Question');
        $at = new \DateTimeImmutable();
        $ask = static fn (string $id, string $question): array => ['id' => $id, 'name' => 'ask_person', 'arguments' => ['question' => $question, 'choices' => ['Oui, classe-le', 'Non', 'Non']], 'signature' => null];
        $rows = static fn (int $from, string $id, string $question): array => [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, $from, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Range le dossier']]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, $from + 1, MessageRole::Assistant, ['text' => '', 'calls' => [$ask($id, $question)]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, $from + 2, MessageRole::Tool, ['call' => $ask($id, $question), 'result' => $question], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, $from + 3, MessageRole::Assistant, ['text' => $question, 'calls' => []], $at),
        ];
        $conversations = $this->service('test.conversations', Conversations::class);

        $conversations->replaceFrom($thread->id, 0, $rows(0, 'q1', 'Je le classe ?'));
        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        self::assertSame(['Je le classe ?'], $this->browser->getCrawler()->filter('.app-chat-thread > [data-role="assistant"] [data-slot="text"]')->each(static fn ($bubble): string => trim($bubble->text())));
        self::assertSame(['Oui, classe-le', 'Non'], $this->browser->getCrawler()->filter('[data-slot="choices"] button')->each(static fn ($button): string => trim($button->text())));

        $conversations->replaceFrom($thread->id, 4, $rows(4, 'q2', 'Lequel ?'));
        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        self::assertCount(2, $this->browser->getCrawler()->filter('[data-slot="choices"] button'), 'seule la dernière question propose encore ses réponses');
        self::assertStringContainsString('Je le classe ?', $this->content(), 'la question passée reste dans le fil');
    }

    public function testAGestureRefusedByANewMessageStaysInTheThreadWithWhatThePersonSaid(): void
    {
        $thread = $this->waiting();
        $call = ['id' => 'call-1', 'name' => 'delete_note', 'arguments' => ['id' => 4], 'signature' => null];
        $at = new \DateTimeImmutable();
        $this->service('test.conversations', Conversations::class)->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Supprime la note 4']]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 1, MessageRole::Assistant, ['text' => '', 'calls' => [$call]], $at),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2, MessageRole::Tool, ['call' => $call, 'result' => 'en attente'], $at),
        ]);

        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'conversation' => $thread->id, 'message' => 'Non, garde-la']);
        $this->browser->request('GET', '/assistant/', ['conversation' => $thread->id]);
        $cards = $this->browser->getCrawler()->filter('.app-chat-thread > .app-chat-turn')->reduce(static fn ($turn): bool => str_contains($turn->text(), 'Supprimer la note 4.'));

        self::assertCount(1, $cards);
        self::assertCount(1, $cards->filter('[data-slot="refused"]:not([hidden])'), 'la personne a refusé, et le fil le dit');
        self::assertCount(0, $cards->filter('[data-slot="actions"]:not([hidden])'), 'plus rien à décider');
    }

    public function testTrashedThreadsAreListedApartAndComeBackOnlyForTheirOwnerWithTheFormToken(): void
    {
        $kept = $this->thread('anne', 'Gardé');
        $thrown = $this->chat()->trash($this->thread('anne', 'Jeté'));
        $paul = $this->chat()->trash($this->thread('paul', 'De Paul'));

        $this->browser->request('GET', '/assistant/conversations', ['corbeille' => 1]);
        self::assertSame(['Jeté'], $this->browser->getCrawler()->filter('tbody tr td:nth-child(2)')->each(static fn ($cell): string => trim($cell->text())));
        $this->browser->request('GET', '/assistant/conversations');
        self::assertSame(['Gardé'], $this->titlesListed(), 'la corbeille ne se mêle pas aux autres fils');

        $this->browser->request('POST', '/assistant/conversations/restauration', ['_token' => 'faux', 'ids' => [$thrown->id]]);
        self::assertSame(404, $this->statusCode());
        $this->browser->request('POST', '/assistant/conversations/restauration', ['_token' => $this->token(), 'ids' => [$thrown->id, $paul->id, $kept->id]]);
        self::assertSame('/assistant/conversations?corbeille=1&restaurees=1', $this->browser->getInternalResponse()->getHeader('Location'));

        self::assertNull($this->chat()->find($thrown->id, 'anne')?->trashedAt);
        self::assertNotNull($this->chat()->find($paul->id, 'paul')?->trashedAt, 'le fil d\'un autre reste où il est');
    }

    public function testAnAnswerKeepsItsRunAndLinksToItsCallsOnlyForWhoCanOpenTheFollowUpPages(): void
    {
        $this->browser->request('POST', '/assistant/messages', ['_token' => $this->token(), 'message' => 'Salut']);
        $id = (string) $this->browser->getResponse()->headers->get('Synapse-Conversation');
        $thread = $this->chat()->find($id, 'anne');
        self::assertNotNull($thread);
        $messages = $this->chat()->messages($thread);
        $run = $messages[\count($messages) - 1]->content['run'] ?? null;
        self::assertIsString($run, 'la réponse garde le tour qui l\'a faite');

        $this->browser->request('GET', '/assistant/', ['conversation' => $id]);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-slot="run"]'), 'sans le rôle des pages de suivi, pas de lien');

        $screen = new ChatScreen($this->chat(), $this->service(TestChatSetup::class, TestChatSetup::class), new Markdown());
        $open = new ChatExtension($screen, new CsrfTokenManager(), $this->service('router', UrlGeneratorInterface::class));
        self::assertSame('/ia/appels?vue=reponses&reponse='.$run, $open->trace($run), 'pages de suivi ouvertes à tous : le lien mène aux appels de ce tour');
        self::assertNull($open->trace(null));
    }

    private function thread(string $account, string $title, ?string $subject = null): Conversation
    {
        return $this->chat()->rename($this->chat()->open(TestPurpose::Chat, $account, $subject), $title);
    }

    /**
     * @return array{string|null, TitleSource|null}
     */
    private function titleOf(Conversation $thread): array
    {
        $kept = $this->chat()->find($thread->id, 'anne');

        return [$kept?->title, $kept?->titleSource];
    }

    private function waiting(): Conversation
    {
        $thread = $this->thread('anne', 'En attente')->paused([
            'from' => 1,
            'pending' => [['id' => 'call-1', 'name' => 'delete_note', 'arguments' => ['id' => 4], 'signature' => null, 'description' => 'Supprimer la note 4.']],
        ]);
        $this->service('test.conversations', Conversations::class)->update($thread);

        return $thread;
    }

    private function token(): string
    {
        $this->browser->request('GET', '/assistant/');

        return (string) $this->browser->getCrawler()->filter('input[name="_token"]')->first()->attr('value');
    }

    /**
     * @return list<string>
     */
    private function titlesListed(): array
    {
        return $this->browser->getCrawler()->filter('tbody tr td:nth-child(2) a')->each(static fn ($link): string => trim($link->text()));
    }

    private function statusCode(): int
    {
        return $this->browser->getInternalResponse()->getStatusCode();
    }

    private function content(): string
    {
        return $this->browser->getInternalResponse()->getContent();
    }

    private function refusal(): ?string
    {
        $body = json_decode($this->content(), true);

        return \is_array($body) && \is_string($body['message'] ?? null) ? $body['message'] : null;
    }

    private function chat(): Chat
    {
        return $this->service('test.chat', Chat::class);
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
