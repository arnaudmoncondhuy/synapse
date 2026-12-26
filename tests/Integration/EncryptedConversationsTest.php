<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\Step;
use ArnaudMoncondhuy\Synapse\Agent\Text;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\ConversationVault;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineConversations;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineHeldAnswerStore;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackground;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackgroundHandler;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\AnswerFailed;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Conversation\ReadFile;
use ArnaudMoncondhuy\Synapse\Conversation\Summarizer;
use ArnaudMoncondhuy\Synapse\ConversationAttachment;
use ArnaudMoncondhuy\Synapse\ConversationCipher;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\HeldAnswer;
use ArnaudMoncondhuy\Synapse\MessageQuery;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\SearchClosed;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryAnswerQueue;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\AccountCipher;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\HeardLogs;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\DeleteNoteTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\Text as TextContent;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Uid\Uuid;

/**
 * Ce que la base garde d'une conversation quand l'application a un chiffreur : ses tables se lisent
 * ici telles qu'elles sont, sans passer par le paquet.
 */
final class EncryptedConversationsTest extends TestCase
{
    /** Ce que le parcours complet écrit, et qu'aucune table ne doit montrer. */
    private const array SAID = [
        'la question' => 'Mon vélo grince à l\'arrière',
        'la question confiée au worker' => 'Retrouve la fiche de Mme Hébrard',
        'le nom demandé à un outil' => 'Hébrard Odette',
        'la réponse d\'un outil' => 'Fiche de Hébrard',
        'un morceau du texte provisoire' => 'Odette passe',
        'la réponse du worker' => 'Odette passe chercher sa bicyclette jeudi',
        'l\'étape en cours' => 'J\'ouvre le carnet Hébrard',
        'l\'échec dit à la personne' => 'Le garage n\'a pas répondu à temps',
        'le contenu d\'un fichier' => '%PDF-1.4 facture de la fourche',
        'le nom d\'un fichier' => 'fourche-été.pdf',
        'le texte lu dans un fichier' => 'Fourche réglée : 84 euros',
        'le nom donné au fil' => 'Vélo de Mme Hébrard',
        'le résumé' => 'Décidé : changer la chaîne',
        'le geste à accorder' => 'numéro 7319',
        'le message de l\'application' => 'Ta pièce est arrivée',
        'ses données' => 'pignon doré',
        'la phrase dite' => 'Elle arrive jeudi',
        'le son' => 'RIFF-voix-de-l-atelier',
        'la réponse gardée ailleurs' => 'Envoyer le devis à Odette',
    ];

    private Connection $connection;

    private DoctrineConversations $kept;

    private MockModelClient $client;

    private MockClock $clock;

    /** @var list<ResultInterface|\Throwable> */
    private array $script = [];

    /** @var (\Closure(): void)|null ce qui se passe juste avant chaque mot d'une réponse en flux */
    private ?\Closure $beforeWord = null;

    protected function setUp(): void
    {
        AccountCipher::$root = AccountCipher::ROOT;
        $this->clock = new MockClock('2026-12-26 10:00:00');
        $this->connection = self::database();
        $this->kept = $this->conversations();
    }

    protected function tearDown(): void
    {
        AccountCipher::$root = AccountCipher::ROOT;
    }

    public function testNothingOfAConversationIsLeftInClearInTheDatabaseFromTheQuestionToTheApproval(): void
    {
        $read = $this->wholeThread();

        self::assertSame([], self::foundIn($read), 'rien de ce qui s\'est dit ne se lit dans les tables');
        self::assertStringContainsString('compte-1', $read);
        self::assertStringContainsString('atelier:12', $read, 'le compte et le sujet, eux, restent lisibles');
    }

    public function testWithoutACipherTheSameConversationIsKeptInClearAsBefore(): void
    {
        $this->kept = $this->conversations(null);

        $read = $this->wholeThread(null);

        self::assertSame(array_keys(self::SAID), self::foundIn($read), 'chaque texte du parcours se trouve bien par cette lecture');
        self::assertStringNotContainsString('"sealed"', $read);
        self::assertTrue($this->chat([])->searchable());
    }

    public function testTheSameConversationIsKeptClosedInPostgres(): void
    {
        $url = getenv('SYNAPSE_TEST_POSTGRES_URL');

        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('SYNAPSE_TEST_POSTGRES_URL ne nomme aucune base PostgreSQL.');
        }

        $this->connection = self::database(DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql'])->parse($url)));
        $this->kept = $this->conversations();

        self::assertSame([], self::foundIn($this->wholeThread()));
        self::assertFalse($this->kept->keepsClearText());
        self::assertFalse($this->heldAnswers(new AccountCipher())->keepsClearText());
        self::assertTrue($this->kept->cipherWorks());

        $late = $this->conversations(null);
        $thread = $late->latest('compte-1')[0];
        $late->update($thread->paused(['gestures' => [['label' => 'Effacer la note']]]));
        self::assertTrue($this->kept->keepsClearText());
        self::assertSame(1, $this->kept->encryptKept());
        self::assertFalse($this->kept->keepsClearText());
    }

    public function testAnEncryptedThreadReadsBackAsItWasWritten(): void
    {
        $this->wholeThread();
        $chat = $this->chat([]);
        $thread = $chat->latest('compte-1', 'atelier:12')[0];
        $messages = $chat->messages($thread);

        self::assertSame(self::SAID['le nom donné au fil'], $thread->title);
        self::assertSame(self::SAID['la question'], $messages[0]->text);
        $file = $chat->attachment($thread, $messages[0]->id, 1);
        self::assertSame([self::SAID['le contenu d\'un fichier'], self::SAID['le nom d\'un fichier'], 'application/pdf'], [$file?->bytes, $file?->name, $file?->format]);
        self::assertSame(base64_encode(self::SAID['le contenu d\'un fichier']), $messages[0]->files()[1]['data'] ?? null, 'la pièce jointe revient avec son message');
        $posted = $chat->findMessages('compte-1', new MessageQuery(withData: 'piece'))[0];
        self::assertSame([self::SAID['le message de l\'application'], ['piece' => self::SAID['ses données']]], [$posted->text, $posted->data()], 'les données se cherchent par le nom de leur clé');
        self::assertSame(self::SAID['le son'], $chat->voice($thread, $posted->id)?->bytes);
    }

    public function testLinesWrittenInClearBeforeTheCipherAreStillReadAndCloseWhenTheyAreRewritten(): void
    {
        $this->kept = $this->conversations(null);
        $before = $this->oldThread('{"sealed":"v1:cela ressemble à une ligne chiffrée"}');
        $clear = $this->rows();

        $this->kept = $this->conversations();
        $chat = $this->chat([]);
        $thread = $chat->find($before->id, 'compte-1') ?? self::fail('le fil ancien se lit');

        self::assertSame('Un ancien nom', $thread->title);
        self::assertSame(['{"sealed":"v1:cela ressemble à une ligne chiffrée"}', 'Une ancienne réponse'], array_map(static fn (ConversationMessage $message): string => $message->text, $chat->messages($thread)), 'un texte qui imite une ligne chiffrée reste celui de la personne');
        self::assertSame('ancien contenu', $chat->attachment($thread, $chat->messages($thread)[0]->id, 1)?->bytes);
        self::assertSame($clear, $this->rows(), 'lire n\'écrit rien');

        $chat->rename($thread, 'Un nouveau nom');
        self::assertStringNotContainsString('Un nouveau nom', $this->rows());
        self::assertStringNotContainsString('Un ancien nom', $this->rows());
        self::assertSame('Un nouveau nom', $this->kept->find($thread->id)?->title);
    }

    public function testTheCommandEncryptsTheOldConversationsAndASecondRunFindsNothingToDo(): void
    {
        $this->kept = $this->conversations(null);
        $old = $this->oldThread('Mon vélo grince');
        $this->connection->executeStatement('UPDATE '.DoctrineConversations::MESSAGES.' SET text = NULL');
        $other = $this->oldThread('Autre fil');
        $this->kept = $this->conversations();
        self::assertTrue($this->kept->keepsClearText());

        self::assertSame(2, $this->kept->encryptKept());
        self::assertSame(0, $this->kept->encryptKept());

        $read = $this->rows();
        self::assertFalse($this->kept->keepsClearText());

        foreach (['Un ancien nom', 'Un ancien résumé', 'Mon vélo grince', 'Une ancienne réponse', 'Autre fil', 'ancien contenu', 'ancien.pdf'] as $text) {
            self::assertStringNotContainsString($text, $read);
        }

        $messages = $this->kept->messages($old->id);
        self::assertSame(['Mon vélo grince', 'Une ancienne réponse'], array_map(static fn (ConversationMessage $message): string => $message->text, $messages));
        self::assertSame(base64_encode('ancien contenu'), $messages[0]->files()[1]['data'] ?? null);
        self::assertSame(['Un ancien nom', 'Un ancien résumé'], [$this->kept->find($old->id)?->title, $this->kept->find($old->id)?->summary]);
        self::assertSame('Autre fil', $this->kept->messages($other->id)[0]->text);
    }

    public function testWhatAProcessStillWithoutTheCipherWroteInAnEncryptedThreadIsSeenAndEncrypted(): void
    {
        $thread = $this->oldThread('Mon vélo grince');
        self::assertFalse($this->kept->keepsClearText());
        $late = $this->conversations(null);
        $now = $this->clock->now();

        foreach ([
            'l\'étape' => static fn (Conversation $read): Conversation => $read->doing('J\'ouvre le carnet', $now),
            'l\'échec' => static fn (Conversation $read): Conversation => $read->failing('Le garage est fermé'),
            'l\'accord' => static fn (Conversation $read): Conversation => $read->paused(['gestures' => [['label' => 'Effacer la note du carnet']]]),
        ] as $what => $written) {
            $late->update($written($late->find($thread->id) ?? self::fail('le fil se lit')));

            self::assertTrue($this->kept->keepsClearText(), $what);
            self::assertSame(1, $this->kept->encryptKept(), $what);
            self::assertFalse($this->kept->keepsClearText(), $what);
            self::assertDoesNotMatchRegularExpression('/carnet|garage/', $this->rows(), $what);
        }

        self::assertSame(['Un ancien nom', 'Un ancien résumé'], [$this->kept->find($thread->id)?->title, $this->kept->find($thread->id)?->summary], 'le nom et le résumé chiffrés sont restés');

        $late->replaceFrom($thread->id, 2, [new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2, MessageRole::Tool, ['call' => ['id' => 'c', 'name' => 'look_up'], 'result' => 'Fiche du carnet'], $now)]);
        self::assertTrue($this->kept->keepsClearText(), 'la réponse d\'un outil n\'a pas de texte à plat');
        self::assertSame(1, $this->kept->encryptKept());
        self::assertFalse($this->kept->keepsClearText());
    }

    public function testTheAnswersHeldBeforeTheCipherAreEncryptedByTheCommandToo(): void
    {
        $held = new HeldAnswer('devis:1', 'compte-1', 'chat', ['geste' => 'Envoyer à Odette'], $this->clock->now(), $this->clock->now()->modify('+1 day'));
        $this->heldAnswers(null)->hold($held);
        $store = $this->heldAnswers(new AccountCipher());
        self::assertTrue($store->keepsClearText());

        self::assertSame(1, $store->encryptKept());
        self::assertSame(0, $store->encryptKept());

        self::assertFalse($store->keepsClearText());
        self::assertStringNotContainsString('Odette', $this->rows());
        self::assertEquals($held, $store->take('devis:1', 'compte-1', $this->clock->now()));
    }

    public function testAConversationWhoseKeyIsLostSaysSoAndLeavesTheOthersReadable(): void
    {
        $chat = $this->chat([new TextResult('Je note.')]);
        $lost = $chat->open(TestPurpose::Chat, 'compte-1');
        self::drain($chat->say($lost, new UserMessage(new TextContent('Un secret perdu'), new ReadFile(new Document('octets', 'application/pdf', 'perdu.pdf'), 'Un texte perdu'))));
        AccountCipher::$root = 'une autre clé';
        $this->clock->sleep(60);
        $fresh = $chat->open(TestPurpose::Chat, 'compte-1');
        self::drain($chat->say($fresh, 'Bonjour'));

        self::assertSame(['Bonjour', Conversation::UNREADABLE_TITLE], array_map(static fn (Conversation $thread): string => $thread->title, $chat->latest('compte-1')), 'la liste reste entière');
        $messages = $chat->messages($lost);
        self::assertSame([ConversationMessage::UNREADABLE, ConversationMessage::UNREADABLE], array_map(static fn (ConversationMessage $message): string => $message->text, $messages));
        self::assertSame([MessageRole::User, MessageRole::Assistant], array_map(static fn (ConversationMessage $message): MessageRole => $message->role, $messages), 'chacun garde sa place et son auteur');
        self::assertNull($chat->attachment($lost, $messages[0]->id, 1));
    }

    public function testTheModelReceivesNeitherTheClosedTextNorACallOfAnUnreadableAnswer(): void
    {
        $chat = $this->chat([self::calls('look_up', ['name' => 'Odette']), new TextResult('Voici Odette.'), new TextResult('Entendu.')]);
        $thread = $chat->open(TestPurpose::Chat, 'compte-1');
        self::drain($chat->say($thread, 'Cherche Odette'));
        $this->connection->update(DoctrineConversations::MESSAGES, ['content' => '{"sealed":"v1:ligne-perdue"}'], ['conversation' => $thread->id, 'position' => 2]);

        $answer = self::drain($chat->say($chat->find($thread->id, 'compte-1') ?? $thread, 'Et maintenant ?'));

        $sent = self::sent($this->client->getCalls()[2]);
        self::assertSame('Entendu.', $answer->text());
        self::assertStringContainsString('Cherche Odette', $sent);
        self::assertStringContainsString('Voici Odette.', $sent, 'ce qui se lit encore de cette réponse part');
        self::assertStringNotContainsString('ligne-perdue', $sent);
        self::assertStringNotContainsString('call-look_up', $sent, 'un appel sans sa réponse ferait refuser l\'envoi');
    }

    public function testAnUnreadableQuestionIsNotAnsweredAndThePersonIsAskedToWriteAgain(): void
    {
        $chat = $this->chat([new \RuntimeException('panne'), new TextResult('Bonjour.')]);
        $thread = $chat->open(TestPurpose::Chat, 'compte-1');

        try {
            self::drain($chat->say($thread, 'Une question'));
            self::fail('La panne doit remonter.');
        } catch (\RuntimeException) {
        }

        AccountCipher::$root = 'une autre clé';
        $calls = \count($this->client->getCalls());

        try {
            self::drain($chat->retry($chat->find($thread->id, 'compte-1') ?? $thread));
            self::fail('Une question illisible ne se rejoue pas.');
        } catch (AnswerFailed $failed) {
            self::assertSame(AnswerFailed::UNREADABLE, $failed->getMessage());
        }

        self::assertCount($calls, $this->client->getCalls(), 'aucun modèle n\'est appelé');
        self::assertSame('Bonjour.', self::drain($chat->say($chat->find($thread->id, 'compte-1') ?? $thread, 'Je recommence'))->text(), 'un nouveau message reprend le fil');
    }

    public function testWhatDoesNotOpenIsKeptAsItIsAndReadsAgainWhenTheKeyComesBack(): void
    {
        $thread = $this->oldThread('Mon vélo grince');
        AccountCipher::$root = 'une autre clé';

        $unread = $this->kept->find($thread->id) ?? self::fail('le fil se lit');
        self::assertSame([Conversation::UNREADABLE_TITLE, Conversation::UNREADABLE_SUMMARY], [$unread->title, $unread->summary]);
        $this->kept->update($unread);
        $messages = $this->kept->messages($thread->id);
        self::assertTrue($this->kept->annotate($messages[0]->id, ['mark' => 'x']));
        $this->kept->replaceFrom($thread->id, 0, $messages);

        AccountCipher::$root = AccountCipher::ROOT;
        self::assertSame(['Un ancien nom', 'Un ancien résumé'], [$this->kept->find($thread->id)?->title, $this->kept->find($thread->id)?->summary]);
        self::assertSame(['Mon vélo grince', 'Une ancienne réponse'], array_map(static fn (ConversationMessage $message): string => $message->text, $this->kept->messages($thread->id)));
        self::assertSame('ancien contenu', $this->kept->attachment($thread->id, $messages[0]->id, 1)?->bytes);
    }

    public function testTheLogSaysThatAConversationDoesNotOpenWithoutAnythingItHolds(): void
    {
        $logger = new HeardLogs();
        $thread = $this->oldThread('Mon vélo grince');
        AccountCipher::$root = 'une autre clé';

        new DoctrineConversations($this->connection, new ConversationVault(new AccountCipher(), $logger))->messages($thread->id);

        self::assertCount(1, $logger->lines, 'une fois, pas une fois par message');
        self::assertStringContainsString('RuntimeException', $logger->lines[0]);
        self::assertStringNotContainsString('v1:', $logger->lines[0], 'l\'exception du chiffreur cite la ligne ; le journal, non');
    }

    public function testEachThreadIsEncryptedWithTheKeyOfItsOwnAccount(): void
    {
        $thread = $this->oldThread('Mon vélo grince');

        $this->connection->update(DoctrineConversations::TABLE, ['account' => 'compte-2'], ['id' => $thread->id]);

        self::assertSame(Conversation::UNREADABLE_TITLE, $this->kept->find($thread->id)?->title, 'la clé d\'un autre compte n\'ouvre rien');
        self::assertTrue($this->kept->messages($thread->id)[0]->unreadable());
    }

    public function testAnAnswerWhoseFailureCannotEvenBeWrittenIsNotReplayedByTheTransport(): void
    {
        $chat = $this->chat([self::calls('look_up', ['name' => 'Odette']), new TextResult('Voici Odette.')], $queue = new InMemoryAnswerQueue());
        $chat->sayLater($chat->open(TestPurpose::Chat, 'compte-1'), 'Cherche Odette');
        $this->beforeWord = static function (): void {
            AccountCipher::$root = '';
        };
        $logs = new HeardLogs();

        new AnswerInBackgroundHandler($chat, $logs)(new AnswerInBackground($queue->take() ?? self::fail('la réponse attend un worker')));

        self::assertCount(2, $this->client->getCalls(), 'ni le modèle ni l\'outil ne repartent');
        self::assertCount(2, $logs->lines, 'la réponse manquée, puis son échec qui ne s\'écrit pas');
        self::assertStringContainsString('RuntimeException', $logs->lines[1]);
        self::assertStringNotContainsString('Odette', implode('', $logs->lines));
    }

    #[DataProvider('brokenCiphers')]
    public function testACipherThatFailsWritesNothingRatherThanTheTextInClear(ConversationCipher $cipher): void
    {
        $this->kept = $this->conversations($cipher);

        try {
            $this->oldThread('Mon vélo grince');
            self::fail('Rien ne s\'écrit sans être chiffré.');
        } catch (\RuntimeException $refused) {
            self::assertStringContainsString('synapse.conversation_cipher', $refused->getMessage());
            self::assertStringNotContainsString('Un ancien nom', $refused->getMessage().$refused->getPrevious()?->getMessage(), 'le refus ne cite pas le texte');
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.DoctrineConversations::TABLE));
    }

    /**
     * @return iterable<string, array{ConversationCipher}>
     */
    public static function brokenCiphers(): iterable
    {
        yield 'en panne' => [new class implements ConversationCipher {
            public function encrypt(string $text, ?string $account): string
            {
                throw new \LogicException('Impossible de chiffrer « '.$text.' ».');
            }

            public function decrypt(string $encrypted, ?string $account): ?string
            {
                return null;
            }
        }];

        yield 'qui rend le texte tel quel' => [new class implements ConversationCipher {
            public function encrypt(string $text, ?string $account): string
            {
                return $text;
            }

            public function decrypt(string $encrypted, ?string $account): string
            {
                return $encrypted;
            }
        }];

        yield 'qui rend des octets' => [new class implements ConversationCipher {
            public function encrypt(string $text, ?string $account): string
            {
                return "\xff\xfe".strrev($text);
            }

            public function decrypt(string $encrypted, ?string $account): ?string
            {
                return null;
            }
        }];
    }

    public function testEncryptedConversationsRefuseASearchByWordsInsteadOfFindingNothing(): void
    {
        $chat = $this->chat([]);
        $thread = $this->oldThread('Mon vélo grince');

        self::assertFalse($chat->searchable());
        self::assertSame([$thread->id], array_map(static fn (Conversation $found): string => $found->id, $chat->search('compte-1', null, '')), 'sans mots, les fils se listent');
        self::assertCount(2, $chat->findMessages('compte-1', new MessageQuery(conversation: $thread->id)));

        foreach ([
            static fn (): array => $chat->search('compte-1', null, 'vélo'),
            static fn (): array => $chat->findConversations('compte-1', new ConversationQuery(words: 'vélo')),
            static fn (): array => $chat->findMessages('compte-1', new MessageQuery(containing: 'vélo')),
            static fn (): array => $chat->findMessages('compte-1', new MessageQuery(startingWith: 'Mon')),
        ] as $search) {
            try {
                $search();
                self::fail('Une recherche par les mots se refuse.');
            } catch (SearchClosed $closed) {
                self::assertSame(SearchClosed::MESSAGE, $closed->getMessage());
            }
        }
    }

    public function testAHeldAnswerWhoseKeyIsLostIsTreatedAsGone(): void
    {
        $store = $this->heldAnswers(new AccountCipher());
        $store->hold(new HeldAnswer('devis:1', 'compte-1', 'chat', ['geste' => 'Envoyer'], $this->clock->now(), $this->clock->now()->modify('+1 day')));
        self::assertSame(['geste' => 'Envoyer'], $store->find('devis:1')?->answer);

        AccountCipher::$root = 'une autre clé';

        self::assertNull($store->find('devis:1'));
        self::assertNull($store->take('devis:1', 'compte-1', $this->clock->now()));
    }

    /**
     * Un fil où tout ce qu'une conversation peut garder s'écrit, et ce que les tables en ont montré à
     * chaque étape.
     */
    private function wholeThread(?ConversationCipher $cipher = new AccountCipher()): string
    {
        $said = self::SAID;
        $queue = new InMemoryAnswerQueue();
        $chat = $this->chat([
            new TextResult('Je regarde.'),
            self::calls('look_up', ['name' => $said['le nom demandé à un outil']]),
            new TextResult($said['la réponse du worker'].'.'),
        ], $queue);
        $thread = $chat->open(TestPurpose::Chat, 'compte-1', 'atelier:12');
        self::drain($chat->say($thread, new UserMessage(
            new TextContent($said['la question']),
            new ReadFile(new Document($said['le contenu d\'un fichier'], 'application/pdf', $said['le nom d\'un fichier']), $said['le texte lu dans un fichier']),
        )));
        $read = $this->rows();

        $request = $chat->sayLater($thread, $said['la question confiée au worker']);
        $drafts = [];
        $this->beforeWord = function () use (&$read, &$drafts, $thread, $chat): void {
            $this->clock->sleep(1);
            $drafts[] = $chat->messages($thread, false)[2]->writing();
            $read .= $this->rows();
        };
        $chat->answerQueued($queue->take() ?? self::fail('la réponse attend un worker'));
        $this->beforeWord = null;
        self::assertNotSame([], array_filter($drafts), 'le texte provisoire s\'est bien écrit en base en chemin');
        self::assertSame(Ending::Answered, self::drain($chat->follow($request))->ending);
        $read .= $this->rows();

        $lost = $chat->sayLater($thread, 'Encore une chose');
        self::assertTrue($chat->working($lost, $said['l\'étape en cours']));
        $read .= $this->rows();
        $chat->failed($lost, $said['l\'échec dit à la personne']);
        $read .= $this->rows();

        $chat->rename($chat->find($thread->id, 'compte-1') ?? $thread, $said['le nom donné au fil']);
        $posted = Uuid::v7()->toRfc4122();
        $chat->post($chat->find($thread->id, 'compte-1') ?? $thread, $said['le message de l\'application'], ['piece' => $said['ses données']], $posted, $said['la phrase dite']);
        $chat->keepVoice($thread, $posted, $said['le son']);
        $read .= $this->rows();

        $long = $this->chat([new TextResult($said['le résumé']), self::calls('delete_note', ['id' => 7, 'pourquoi' => $said['le geste à accorder']])], summarize: true);
        $second = $long->open(TestPurpose::Chat, 'compte-1');
        $this->fill($second);
        self::assertCount(1, self::drain($long->say($second, 'Efface la note'))->pending, 'un accord attend');
        $read .= $this->rows();

        $this->heldAnswers($cipher)->hold(new HeldAnswer('devis:1', 'compte-1', 'chat', ['geste' => $said['la réponse gardée ailleurs']], $this->clock->now(), $this->clock->now()->modify('+1 day')));

        return $read.$this->rows();
    }

    private function conversations(?ConversationCipher $cipher = new AccountCipher()): DoctrineConversations
    {
        return new DoctrineConversations($this->connection, new ConversationVault($cipher));
    }

    private function heldAnswers(?ConversationCipher $cipher): DoctrineHeldAnswerStore
    {
        return new DoctrineHeldAnswerStore($this->connection, new ConversationVault($cipher));
    }

    /**
     * Un fil écrit d'un coup : un nom, un résumé, une question et son fichier, une réponse.
     */
    private function oldThread(string $question): Conversation
    {
        $now = $this->clock->now();
        $thread = new Conversation(Uuid::v7()->toRfc4122(), 'compte-1', null, 'chat', 'Un ancien nom', $now, $now, null, 'Un ancien résumé');
        $this->kept->add($thread);
        $this->kept->replaceFrom($thread->id, 0, [
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 0, MessageRole::User, ['parts' => [['type' => 'text', 'text' => $question], ['type' => 'document', 'format' => 'application/pdf', 'name' => 'ancien.pdf', 'data' => base64_encode('ancien contenu')]]], $now),
            new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 1, MessageRole::Assistant, ['text' => 'Une ancienne réponse', 'calls' => []], $now),
        ]);

        return $thread;
    }

    /**
     * Des échanges assez longs pour que le début du fil se résume.
     */
    private function fill(Conversation $thread): void
    {
        $rows = [];

        for ($i = 0; $i < 40; ++$i) {
            $rows[] = new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2 * $i, MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'message '.$i.' '.str_repeat('mot ', 900)]]], $this->clock->now());
            $rows[] = new ConversationMessage(Uuid::v7()->toRfc4122(), $thread->id, 2 * $i + 1, MessageRole::Assistant, ['text' => 'réponse '.$i, 'calls' => []], $this->clock->now());
        }

        $this->kept->replaceFrom($thread->id, 0, $rows);
    }

    /**
     * Tout ce que gardent les tables, octet pour octet, une valeur par ligne.
     */
    private function rows(): string
    {
        $read = '';

        foreach ([DoctrineConversations::TABLE, DoctrineConversations::MESSAGES, DoctrineConversations::ATTACHMENTS, DoctrineHeldAnswerStore::TABLE] as $table) {
            foreach ($this->connection->fetchAllAssociative('SELECT * FROM '.$table) as $row) {
                foreach ($row as $value) {
                    $read .= (\is_resource($value) ? stream_get_contents($value) : $value)."\n";
                }
            }
        }

        return $read;
    }

    /**
     * Ceux des textes du parcours qui se lisent là, tels quels, échappés comme en JSON, ou en base64.
     *
     * @return list<string>
     */
    private static function foundIn(string $read): array
    {
        return array_keys(array_filter(self::SAID, static fn (string $said): bool => str_contains($read, $said)
            || str_contains($read, substr((string) json_encode($said), 1, -1))
            || str_contains($read, substr((string) json_encode($said, \JSON_UNESCAPED_UNICODE), 1, -1))
            || str_contains($read, rtrim(base64_encode($said), '='))));
    }

    private static function database(?Connection $connection = null): Connection
    {
        $connection ??= DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $configuration = ORMSetup::createConfiguration(true);
        $configuration->setMetadataDriverImpl(new SimplifiedXmlDriver([\dirname(__DIR__, 2).'/config/doctrine' => 'ArnaudMoncondhuy\\Synapse']));
        $configuration->enableNativeLazyObjects(true);
        $configuration->setUseSchemaEditorApi(true);
        $manager = new EntityManager($connection, $configuration);

        foreach ([DoctrineConversations::ATTACHMENTS, DoctrineConversations::MESSAGES, DoctrineConversations::TABLE, DoctrineHeldAnswerStore::TABLE] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        }

        new SchemaTool($manager)->createSchema(array_map($manager->getClassMetadata(...), [Conversation::class, ConversationMessage::class, ConversationAttachment::class, HeldAnswer::class]));

        return $connection;
    }

    /**
     * @param list<ResultInterface|\Throwable> $script
     */
    private function chat(array $script, ?InMemoryAnswerQueue $queue = null, bool $summarize = false): Chat
    {
        $this->script = $script;
        $this->client = new MockModelClient(function ($model, $payload, array $options): ResultInterface {
            $next = array_shift($this->script) ?? new TextResult('fin du script');

            if ($next instanceof \Throwable) {
                throw $next;
            }

            return true === ($options['stream'] ?? false) ? $this->streamed($next) : $next;
        });
        $platform = new Platform([new Provider('mock', [$this->client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
        ])));
        $log = new InMemoryCallLog();
        $gateway = new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($log, $this->clock), $log, $this->clock);
        $assistant = new Assistant($gateway, new Toolbox([new LookUpTool(), new DeleteNoteTool()]), new PermissionToolAccess(), $store, $log, new RunScope());

        return new Chat($assistant, $this->kept, $this->clock, TestPurpose::class, $summarize ? new Summarizer($gateway, TestPurpose::Sorting) : null, queue: $queue);
    }

    private function streamed(ResultInterface $result): StreamResult
    {
        $usage = new TokenUsage(promptTokens: 100, completionTokens: 10);

        if ($result instanceof ToolCallResult) {
            return new StreamResult((static function () use ($result, $usage): \Generator {
                yield new ToolCallComplete(array_values($result->getContent()));
                yield $usage;
            })());
        }

        $content = $result->getContent();
        $words = preg_split('/(?<= )/', \is_string($content) ? $content : '') ?: [];

        return new StreamResult((function () use ($words, $usage): \Generator {
            foreach ($words as $word) {
                null === $this->beforeWord || ($this->beforeWord)();

                yield new TextDelta($word);
            }

            yield $usage;
        })());
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function calls(string $tool, array $arguments): ToolCallResult
    {
        $result = new ToolCallResult([new ToolCall('call-'.$tool, $tool, $arguments)]);
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 100, completionTokens: 10));

        return $result;
    }

    /**
     * @param \Generator<int, Step|Text, mixed, Answer> $live
     */
    private static function drain(\Generator $live): Answer
    {
        foreach ($live as $ignored) {
        }

        return $live->getReturn();
    }

    /**
     * @param array{payload: mixed, options: array<string, mixed>} $call
     */
    private static function sent(array $call): string
    {
        return (string) json_encode([$call['payload'], $call['options']], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }
}
