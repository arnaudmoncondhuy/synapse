<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Agent\PersonQuestion;
use ArnaudMoncondhuy\Synapse\Agent\Text;
use ArnaudMoncondhuy\Synapse\AnswerRequest;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineConversations;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ApiController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatScreen;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\Conversation\AnswerFailed;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\KeptImage;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\SearchClosed;
use ArnaudMoncondhuy\Synapse\ShownData;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\AccountCipher;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\OwnAnswerQueue;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ReportOnlyData;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestChatSetup;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\VoicePurpose;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

final class ApiTest extends TestCase
{
    private SynapseTestKernel $kernel;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->start();
    }

    /**
     * @param array<string, mixed>        $synapse
     * @param array<string, class-string> $services
     */
    private function start(array $synapse = [], array $services = []): void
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

    public function testEveryRequestSaysItsRevisionAndAnOutdatedApplicationIsAskedToUpdate(): void
    {
        $this->browser->request('GET', '/api/assistant/reglages');
        self::assertSame([400, ApiController::NO_CONTRACT], [$this->code(), $this->json()['message'] ?? null]);

        $this->browser->request('GET', '/api/assistant/reglages', server: ['HTTP_SYNAPSE_CONTRACT' => '0']);
        self::assertSame([426, ApiController::OUTDATED], [$this->code(), $this->json()['message'] ?? null]);

        $this->browser->request('GET', '/api/assistant/reglages', server: ['HTTP_SYNAPSE_CONTRACT' => '1']);
        self::assertSame(200, $this->code());
        self::assertSame('1', $this->browser->getResponse()->headers->get('Synapse-Contract'));
        $settings = $this->json();
        self::assertSame([ApiController::REVISION, ApiController::MINIMUM], [$settings['revision'], $settings['minimum']]);
        self::assertSame(['maxFiles' => ChatController::MAX_FILES, 'maxBytes' => ChatController::MAX_BYTES, 'types' => ChatController::acceptedFormats(audio: true)], $settings['files']);
    }

    public function testAMessageInJsonIsAnsweredInJsonLinesAndItsThreadReadsBackMessageByMessage(): void
    {
        $this->post('/api/assistant/fils', ['subject' => 'projet:1', 'message' => 'Salut']);

        self::assertSame(200, $this->code());
        self::assertSame('application/x-ndjson', $this->browser->getResponse()->headers->get('Content-Type'));
        $lines = array_map(static fn (string $line): mixed => json_decode($line, true), array_filter(explode("\n", $this->browser->getInternalResponse()->getContent())));
        $id = (string) $this->browser->getResponse()->headers->get('Synapse-Conversation');
        $done = end($lines);
        self::assertContains(['type' => 'text', 'text' => 'Bonjour'], $lines);
        self::assertIsArray($done);
        self::assertSame(['done', 'Bonjour', $id, 'Salut'], [$done['type'], $done['answer'], $done['conversation'], $done['title']]);

        $this->get('/api/assistant/fils?subject=projet:1');
        self::assertSame([$id], array_column($this->json()['conversations'], 'id'));

        $this->get('/api/assistant/fils/'.$id);
        $thread = $this->json();
        self::assertSame(['projet:1', false], [$thread['subject'], $thread['answering']]);
        self::assertSame([['user', 'Salut'], ['assistant', 'Bonjour']], array_map(static fn (array $message): array => [$message['role'], $message['text']], $thread['messages']));
    }

    public function testTheApiSaysThatEncryptedThreadsAreNotSearchedByWordsInsteadOfFindingNone(): void
    {
        $this->get('/api/assistant/reglages');
        self::assertTrue($this->json()['searchable'], 'sans chiffreur, les fils se cherchent');

        $this->kernel->shutdown();
        $this->start(['conversation_cipher' => 'app.cipher'], ['app.cipher' => AccountCipher::class]);
        $this->post('/api/assistant/fils', ['message' => 'Mon vélo grince']);

        $this->get('/api/assistant/reglages');
        self::assertFalse($this->json()['searchable']);

        foreach (['', '&all=1', '&trash=1'] as $where) {
            $this->get('/api/assistant/fils?q=grince'.$where);
            self::assertSame([422, SearchClosed::MESSAGE], [$this->code(), $this->json()['message'] ?? null]);
        }

        $this->get('/api/assistant/fils?q=');
        self::assertSame(['Mon vélo grince'], array_column($this->json()['conversations'], 'title'), 'la liste, elle, se lit');
    }

    public function testAThreadIsRenamedAndTrashedOnlyByThePersonItBelongsTo(): void
    {
        $chat = $this->service('test.chat', Chat::class);
        $mine = $chat->open(TestPurpose::Chat, 'anne', null);
        $theirs = $chat->open(TestPurpose::Chat, 'paul', null);

        $this->post('/api/assistant/fils/'.$mine->id.'/nom', ['title' => 'Le devis']);
        self::assertSame('Le devis', $this->json()['title']);
        $this->post('/api/assistant/fils/'.$mine->id.'/corbeille', []);
        self::assertTrue($this->json()['trashed']);

        foreach (['/nom', '/corbeille', ''] as $path) {
            '' === $path ? $this->get('/api/assistant/fils/'.$theirs->id) : $this->post('/api/assistant/fils/'.$theirs->id.$path, ['title' => 'Volé']);
            self::assertSame(404, $this->code(), $path);
        }

        self::assertSame('', $chat->find($theirs->id, 'paul')?->title);
    }

    public function testAPhoneThatWroteOfflineSendsItsThreadAndMessageUnderItsOwnIdentifiersWithoutDoubles(): void
    {
        $thread = '0193f3a4-0000-7000-8000-000000000a01';
        $message = '0193f3a4-0000-7000-8000-000000000a02';

        foreach ([1, 2] as $time) {
            $this->post('/api/assistant/fils', ['conversation' => $thread, 'id' => $message, 'message' => 'Salut']);
            self::assertSame(200, $this->code(), 'envoi '.$time);
            $lines = array_map(static fn (string $line): mixed => json_decode($line, true), array_filter(explode("\n", $this->browser->getInternalResponse()->getContent())));
            $done = end($lines);
            self::assertIsArray($done);
            self::assertSame(['done', 'Bonjour', $thread], [$done['type'], $done['answer'], $done['conversation']], 'envoi '.$time);
        }

        $this->get('/api/assistant/fils/'.$thread);
        $messages = $this->json()['messages'];
        self::assertSame([[$message, 'user'], [$done['message'], 'assistant']], array_map(static fn (array $kept): array => [$kept['id'], $kept['role']], $messages), 'renvoyé, le message ne se double pas');

        $this->post('/api/assistant/fils', ['conversation' => $thread, 'id' => 'pas-un-uuid', 'message' => 'Salut']);
        self::assertSame([422, ApiController::NOT_AN_ID], [$this->code(), $this->json()['message'] ?? null]);

        $theirs = $this->service('test.chat', Chat::class)->open(TestPurpose::Chat, 'paul', null);
        $this->post('/api/assistant/fils', ['conversation' => $theirs->id, 'message' => 'Salut']);
        self::assertSame(404, $this->code(), 'le fil d\'un autre ne s\'ouvre pas sous son identifiant');
    }

    public function testTheMainThreadIsFoundWithoutItsIdentifierAThreadComesBackFromTheTrashAndAMessageIsForgotten(): void
    {
        $this->get('/api/assistant/fils/principal');
        $main = $this->json();
        self::assertTrue($main['main']);
        $this->get('/api/assistant/fils/principal');
        self::assertSame($main['id'], $this->json()['id'], 'un seul fil principal');

        $this->post('/api/assistant/fils', ['conversation' => $main['id'], 'message' => 'Salut']);
        $this->post('/api/assistant/fils/'.$main['id'].'/corbeille', []);
        self::assertTrue($this->json()['trashed']);
        $this->post('/api/assistant/fils/'.$main['id'].'/retour', []);
        self::assertSame([false, false], [$this->json()['trashed'], $this->json()['main']], 'il revient, mais plus comme fil principal');

        $this->get('/api/assistant/fils/'.$main['id']);
        $said = $this->json()['messages'][0]['id'];
        $this->post('/api/assistant/fils/'.$main['id'].'/messages/'.$said.'/oubli', []);
        self::assertSame(204, $this->code());
        $this->get('/api/assistant/fils/'.$main['id']);
        self::assertSame(['assistant'], array_column($this->json()['messages'], 'role'));

        $theirs = $this->service('test.chat', Chat::class)->open(TestPurpose::Chat, 'paul', null);
        foreach (['/retour', '/messages/'.$said.'/oubli'] as $path) {
            $this->post('/api/assistant/fils/'.$theirs->id.$path, []);
            self::assertSame(404, $this->code(), $path);
        }
    }

    public function testAVocalWithItsTranscriptIsAcceptedFromThePhoneAndTheKeptVoiceOfAnAnswerIsServed(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'synapse');
        file_put_contents($file, 'RIFF'.pack('V', 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', 0));
        $this->browser->request('POST', '/api/assistant/fils', ['message' => '', 'read' => ['Rappelle-moi le pain']], ['files' => [new UploadedFile($file, 'vocal.wav', 'audio/wav', null, true)]], ['HTTP_SYNAPSE_CONTRACT' => '1', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        self::assertSame(200, $this->code(), $this->browser->getInternalResponse()->getContent());
        $id = (string) $this->browser->getResponse()->headers->get('Synapse-Conversation');

        $this->get('/api/assistant/fils/'.$id);
        $thread = $this->json();
        self::assertSame('Rappelle-moi le pain', $thread['title'], 'un vocal seul nomme le fil par ce qu\'il dit');
        self::assertSame([['vocal.wav', 'Rappelle-moi le pain']], array_map(static fn (array $kept): array => [$kept['name'], $kept['read']], $thread['messages'][0]['files']));
        self::assertStringStartsWith('audio/', $thread['messages'][0]['files'][0]['format']);

        $answer = $thread['messages'][1]['id'];
        $chat = $this->service('test.chat', Chat::class);
        $conversation = $chat->find($id, 'anne') ?? throw new \LogicException();
        $this->get('/api/assistant/fils/'.$id.'/messages/'.$answer.'/voix');
        self::assertSame(404, $this->code(), 'une réponse qui n\'a rien à dire n\'a pas de voix');

        self::assertTrue($chat->keepVoice($conversation, $answer, 'RIFF-son'));
        $this->get('/api/assistant/fils/'.$id.'/messages/'.$answer.'/voix');
        self::assertSame([200, 'RIFF-son', 'audio/wav'], [$this->code(), $this->browser->getInternalResponse()->getContent(), $this->browser->getResponse()->headers->get('Content-Type')], 'la voix gardée se relit');
    }

    public function testAMessageSaidAtTheMicrophoneComesBackAsDictated(): void
    {
        $this->post('/api/assistant/fils', ['message' => 'Rappelle-moi le pain', 'spoken' => true]);
        self::assertSame(200, $this->code());
        $id = (string) $this->browser->getResponse()->headers->get('Synapse-Conversation');
        $this->post('/api/assistant/fils', ['conversation' => $id, 'message' => 'Merci']);

        $this->get('/api/assistant/fils/'.$id);
        self::assertSame([['user', true], ['assistant', false], ['user', false], ['assistant', false]], array_map(static fn (array $message): array => [$message['role'], $message['dictated']], $this->json()['messages']));
    }

    public function testTheApplicationSetsWhichFilesAreJoinedHereAndInTheWindowAndTheSettingsSayTheRealLimits(): void
    {
        $this->attach('/api/assistant/fils', 'une note', 'note.txt');
        self::assertSame(422, $this->code(), 'sans réglage, le paquet s\'en tient à ses types');

        $this->start(['chat' => ['files' => ['max_bytes' => 2048, 'types' => ['*/*']]]]);
        $this->get('/api/assistant/reglages');
        self::assertSame(2048, $this->json()['files']['maxBytes']);
        self::assertContains('*/*', $this->json()['files']['types']);

        $this->attach('/api/assistant/fils', 'une note', 'note.txt');
        self::assertSame(200, $this->code(), $this->browser->getInternalResponse()->getContent());
        $id = (string) $this->browser->getResponse()->headers->get('Synapse-Conversation');
        $this->get('/api/assistant/fils/'.$id);
        $file = $this->json()['messages'][0]['files'][0];
        self::assertSame(['note.txt', 'text/plain', false], [$file['name'], $file['format'], $file['image']]);
        $this->get($file['url']);
        self::assertSame([200, 'une note'], [$this->code(), $this->browser->getInternalResponse()->getContent()]);
        self::assertStringStartsWith('attachment', (string) $this->browser->getResponse()->headers->get('Content-Disposition'));

        $this->attach('/api/assistant/fils', str_repeat('x', 2049), 'lourd.txt');
        self::assertSame(422, $this->code());
        self::assertStringContainsString('2 Ko', $this->json()['message']);

        self::assertNull($this->browser->request('GET', '/assistant/')->filter('input[type=file]')->attr('accept'), 'la fenêtre suit le même réglage : tout s\'y choisit');
        $this->start(['chat' => ['files' => ['types' => ['text/*']]]]);
        self::assertStringContainsString('text/*', (string) $this->browser->request('GET', '/assistant/')->filter('input[type=file]')->attr('accept'));
    }

    public function testAThreadWrittenToWithoutItsSubjectKeepsItAndAClosedSubjectClosesEveryAddress(): void
    {
        $chat = $this->service('test.chat', Chat::class);
        $mine = $chat->open(TestPurpose::Chat, 'anne', 'projet:1');
        $this->post('/api/assistant/fils', ['conversation' => $mine->id, 'message' => 'Salut']);
        self::assertSame([200, $mine->id], [$this->code(), $this->browser->getResponse()->headers->get('Synapse-Conversation')]);
        self::assertCount(2, $chat->messages($mine));
        $this->post('/api/assistant/fils', ['conversation' => $mine->id, 'subject' => 'projet:2', 'message' => 'Salut']);
        self::assertSame(404, $this->code(), 'un sujet donné doit être le sien');

        $closed = $chat->trash($chat->open(TestPurpose::Chat, 'anne', TestChatSetup::CLOSED));
        $theirs = $chat->trash($chat->open(TestPurpose::Chat, 'paul', null));
        $answers = [];

        foreach (['fermé' => $closed, 'à un autre' => $theirs] as $why => $thread) {
            $said = $chat->restore($thread);
            $chat->post($said, 'Une réponse gardée.', id: $message = (string) Uuid::v7(), spoken: 'Une réponse.');
            $chat->keepVoice($said, $message, 'RIFF');
            $chat->trash($said);
            $base = '/api/assistant/fils/'.$thread->id;
            $requests = [
                ['GET', $base], ['DELETE', $base], ['POST', $base.'/nom'], ['POST', $base.'/corbeille'], ['POST', $base.'/retour'],
                ['POST', $base.'/arret'], ['POST', $base.'/reprise'], ['POST', $base.'/decisions'], ['POST', $base.'/messages/'.$message.'/oubli'],
                ['GET', $base.'/messages/'.$message.'/voix'], ['GET', $base.'/messages/'.$message.'/fichiers/0'],
            ];

            foreach ($requests as [$method, $uri]) {
                $this->browser->request($method, $uri, server: ['HTTP_SYNAPSE_CONTRACT' => '1', 'CONTENT_TYPE' => 'application/json'], content: '{}');
                self::assertSame(404, $this->code(), $why.' : '.$method.' '.$uri);
                $answers[] = $this->browser->getInternalResponse()->getContent();
            }

            $this->post('/api/assistant/fils', ['conversation' => $thread->id, 'message' => 'Salut']);
            self::assertSame(404, $this->code(), $why);
        }

        $this->get('/api/assistant/fils/'.Uuid::v7());
        self::assertSame($this->browser->getInternalResponse()->getContent(), $answers[0], 'un fil fermé ne se distingue pas d\'un fil absent');
        self::assertSame($answers[0], $answers[11], 'ni celui d\'un autre');
        self::assertCount(1, $chat->messages($theirs));
    }

    public function testEveryThreadOfThePersonIsListedWithItsSubjectExceptThoseOfAClosedOne(): void
    {
        $chat = $this->service('test.chat', Chat::class);
        $free = $chat->open(TestPurpose::Chat, 'anne', null);
        $project = $chat->open(TestPurpose::Chat, 'anne', 'projet:1');
        $closed = $chat->open(TestPurpose::Chat, 'anne', TestChatSetup::CLOSED);
        $chat->open(TestPurpose::Chat, 'paul', null);
        $trashed = $chat->trash($chat->open(TestPurpose::Chat, 'anne', 'projet:2'));
        $chat->rename($project, 'Le devis');

        $this->get('/api/assistant/fils?all=1');
        $listed = array_column($this->json()['conversations'], 'subject', 'id');
        ksort($listed);
        $expected = [$free->id => null, $project->id => 'projet:1'];
        ksort($expected);
        self::assertSame($expected, $listed);
        $this->get('/api/assistant/fils?all=1&q=devis');
        self::assertSame([$project->id], array_column($this->json()['conversations'], 'id'));
        $this->get('/api/assistant/fils?all=1&trash=1');
        self::assertSame([$trashed->id], array_column($this->json()['conversations'], 'id'));
        $this->get('/api/assistant/fils');
        self::assertSame([$free->id], array_column($this->json()['conversations'], 'id'), 'sans `all`, le sujet demandé seulement');
        self::assertNotSame($closed->id, $free->id);
    }

    public function testEveryThreadComesOutPageByPageWithoutAGapWhereAClosedSubjectStands(): void
    {
        $chat = $this->service('test.chat', Chat::class);
        $expected = [];

        for ($i = 0; $i < 70; ++$i) {
            $thread = $chat->open(TestPurpose::Chat, 'anne', 0 === $i % 3 ? TestChatSetup::CLOSED : 'projet:'.$i);

            if (0 !== $i % 3) {
                $expected[] = $thread->id;
            }
        }

        $seen = [];
        $page = 0;

        do {
            $this->get('/api/assistant/fils?all=1&page='.(++$page));
            $answer = $this->json();
            $seen = [...$seen, ...array_column($answer['conversations'], 'id')];
        } while ($answer['more'] && $page < 20);

        self::assertCount(\count($expected), $seen);
        self::assertEqualsCanonicalizing($expected, $seen);
    }

    public function testAThreadSaysWhenItWasTrashedAndOnlyThenIsErasedForGood(): void
    {
        $chat = $this->service('test.chat', Chat::class);
        $thread = $chat->open(TestPurpose::Chat, 'anne', null);
        $this->get('/api/assistant/fils/'.$thread->id);
        self::assertSame([false, null], [$this->json()['trashed'], $this->json()['trashedAt']]);

        $this->delete('/api/assistant/fils/'.$thread->id);
        self::assertSame([409, ApiController::NOT_TRASHED], [$this->code(), $this->json()['message']]);

        $this->post('/api/assistant/fils/'.$thread->id.'/corbeille', []);
        self::assertTrue($this->json()['trashed']);
        self::assertSame($chat->find($thread->id, 'anne')?->trashedAt?->format(\DATE_ATOM), $this->json()['trashedAt']);

        $this->delete('/api/assistant/fils/'.$thread->id);
        self::assertSame(204, $this->code());
        self::assertNull($chat->find($thread->id, 'anne'));
        $this->delete('/api/assistant/fils/'.$thread->id);
        self::assertSame(404, $this->code());
    }

    public function testTheApplicationChoosesWhatIsShownOfTheDataOfItsMessages(): void
    {
        $data = ['report' => ['Noté'], 'trace_interne' => 'secret'];

        foreach ([[[], $data], [[ShownData::class => ReportOnlyData::class], ['report' => ['Noté']]]] as [$services, $shown]) {
            $this->start(services: $services);
            $chat = $this->service('test.chat', Chat::class);
            $thread = $chat->open(TestPurpose::Chat, 'anne', null);
            $chat->post($thread, 'C\'est noté.', $data);
            $chat->post($thread, 'Autre chose.', ['trace_interne' => 'secret']);
            $this->get('/api/assistant/fils/'.$thread->id);
            self::assertSame($shown, $this->json()['messages'][0]['data']);
            self::assertSame([] === $services ? ['trace_interne' => 'secret'] : null, $this->json()['messages'][1]['data']);
        }
    }

    public function testWithTheVoiceClosedTheApiServesKeptSoundsAndNeverMakesTheProviderSpeak(): void
    {
        foreach ([true, false] as $open) {
            $this->start(['purposes' => VoicePurpose::class, 'speech_purpose' => 'speech', 'chat' => ['api' => ['speak' => $open]]]);
            $chat = $this->service('test.chat', Chat::class);
            $thread = $chat->open(VoicePurpose::Chat, 'anne', null);
            [$kept, $silent] = [(string) Uuid::v7(), (string) Uuid::v7()];
            $chat->post($thread, 'Un.', id: $kept, spoken: 'Un.');
            $chat->post($thread, 'Deux.', id: $silent, spoken: 'Deux.');
            self::assertTrue($chat->keepVoice($thread, $kept, 'RIFF-son'));
            $base = '/api/assistant/fils/'.$thread->id;

            $this->get('/api/assistant/reglages');
            self::assertSame([true, $open], [$this->json()['voice'], $this->json()['speak']]);
            $this->get($base);
            self::assertSame([true, $open], array_map(static fn (array $message): bool => null !== $message['voice'], $this->json()['messages']), 'une voix qui ne se fera pas ne s\'annonce pas');
            $this->get($base.'/messages/'.$kept.'/voix');
            self::assertSame([200, 'RIFF-son'], [$this->code(), $this->browser->getInternalResponse()->getContent()]);

            $spent = \count($this->service('test.call_log', CallLog::class)->search(new CallQuery()));
            $this->post('/api/assistant/voix', ['text' => 'Bonjour']);
            $codes = [$this->code()];
            $this->get($base.'/messages/'.$silent.'/voix');
            $codes[] = $this->code();
            $calls = \count($this->service('test.call_log', CallLog::class)->search(new CallQuery())) - $spent;

            if ($open) {
                self::assertNotSame([404, 404], $codes);
                self::assertGreaterThan(0, $calls);
            } else {
                self::assertSame([404, 404], $codes);
                self::assertSame(0, $calls);
            }
        }
    }

    public function testTheLastLineSaysAloudWhatAnApplicationThatAnswersItselfKeptWithItsMessage(): void
    {
        $this->start(['answer_queue' => OwnAnswerQueue::class], [OwnAnswerQueue::class => OwnAnswerQueue::class]);
        $chat = $this->service('test.chat', Chat::class);
        $this->service(OwnAnswerQueue::class, OwnAnswerQueue::class)->answer = static function (AnswerRequest $request) use ($chat): void {
            $thread = $chat->find($request->conversation, 'anne') ?? throw new \LogicException();
            $chat->post($thread, 'Tu as **deux** rendez-vous.', spoken: 'Deux rendez-vous.', during: $request);
            $chat->answered($request);
        };

        $done = $this->answerTo(['message' => 'Et demain ?']);
        self::assertSame(['done', 'Tu as **deux** rendez-vous.', 'Deux rendez-vous.'], [$done['type'], $done['answer'], $done['spoken']]);
    }

    public function testTheTextOfAnAnswerGivenElsewhereIsReadFromTheDatabaseAsItIsWrittenAndLeavesNoTrace(): void
    {
        $this->start(['answer_queue' => OwnAnswerQueue::class], [OwnAnswerQueue::class => OwnAnswerQueue::class]);
        $chat = $this->service('test.chat', Chat::class);
        $thread = $chat->open(TestPurpose::Chat, 'anne');
        $request = $chat->sayLater($thread, 'Et demain ?');
        $chat->changeData($thread, (string) $request->message, ['lieu' => 'Rouen']);
        $steps = [
            static fn () => $chat->working($request, 'J\'écris', 'Été : « deux » '),
            static function () use ($chat, $thread, $request): void {
                $chat->post($thread, 'Été : « deux » rendez-vous.', during: $request);
                $chat->answered($request);
            },
        ];
        $texts = [];

        foreach ($chat->follow($request, static function () use (&$steps): void {
            (array_shift($steps) ?? self::fail('La réponse est finie.'))();
        }) as $event) {
            $event instanceof Text && $texts[] = $event->text;
        }

        self::assertSame(['Été : « deux » ', 'rendez-vous.'], $texts);
        $asked = $chat->messages($thread)[0];
        self::assertSame(['Et demain ?', ['lieu' => 'Rouen'], null], [$asked->text, $asked->data(), $asked->writing()]);
        self::assertArrayNotHasKey(ConversationMessage::WRITING, $asked->content);
    }

    public function testAMessageIsAcceptedDuringAnAnswerOnlyWhereTheApplicationSaysSo(): void
    {
        foreach ([false, true] as $allowed) {
            $this->start(['answer_queue' => OwnAnswerQueue::class, 'chat' => ['while_answering' => $allowed]], [OwnAnswerQueue::class => OwnAnswerQueue::class]);
            $chat = $this->service('test.chat', Chat::class);
            $thread = $chat->open(TestPurpose::Chat, 'anne', null);
            $first = $chat->sayLater($thread, 'Un');
            $this->get('/api/assistant/reglages');
            self::assertSame($allowed, $this->json()['whileAnswering']);
            $this->service(OwnAnswerQueue::class, OwnAnswerQueue::class)->answer = static function (AnswerRequest $request) use ($chat, $thread, $first): void {
                $chat->post($thread, 'Réponse deux', during: $request);
                $chat->answered($request);
                $chat->post($thread, 'Réponse un', during: $first);
                $chat->answered($first);
            };

            if (!$allowed) {
                $this->post('/api/assistant/fils', ['conversation' => $thread->id, 'message' => 'Deux']);
                self::assertSame([409, AnswerFailed::BUSY], [$this->code(), $this->json()['message']]);

                continue;
            }

            $done = $this->answerTo(['conversation' => $thread->id, 'message' => 'Deux']);
            self::assertSame(['done', 'Réponse deux'], [$done['type'], $done['answer']]);
            self::assertSame($chat->messages($thread)[3]->id, $done['message'], 'la réponse à ce message, pas la dernière arrivée');
            self::assertSame(['Un', 'Réponse un', 'Deux', 'Réponse deux'], array_column($chat->messages($thread), 'text'));
        }
    }

    /**
     * La dernière ligne de la réponse à ce message.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function answerTo(array $body): array
    {
        $this->post('/api/assistant/fils', $body);
        $lines = array_values(array_filter(explode("\n", $this->browser->getInternalResponse()->getContent())));
        $done = json_decode((string) end($lines), true);
        self::assertIsArray($done, $this->browser->getInternalResponse()->getContent());

        /* @var array<string, mixed> $done */
        return $done;
    }

    private function attach(string $uri, string $bytes, string $name): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'synapse');
        file_put_contents($file, $bytes);
        $this->browser->request('POST', $uri, ['message' => 'Regarde'], ['files' => [new UploadedFile($file, $name, null, null, true)]], ['HTTP_SYNAPSE_CONTRACT' => '1', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
    }

    private function delete(string $uri): void
    {
        $this->browser->request('DELETE', $uri, server: ['HTTP_SYNAPSE_CONTRACT' => '1']);
    }

    public function testOnlyTheLastMessagesComeWhenAskedInTheOrderOfTheThreadAndTheAnswerSaysThereAreOthers(): void
    {
        $thread = $this->filled([...self::exchanges(3)]);

        $this->get('/api/assistant/fils/'.$thread);
        self::assertSame(['Question 1', 'Réponse 1', 'Question 2', 'Réponse 2', 'Question 3', 'Réponse 3'], array_column($this->json()['messages'], 'text'));
        self::assertFalse($this->json()['earlier'], 'sans last, tout le fil vient');
        $whole = $this->json()['messages'];

        foreach (['/api/assistant/fils/'.$thread, '/api/assistant/fils/principal'] as $address) {
            $this->get($address.'?last=3');
            self::assertSame([\array_slice($whole, -3), true], [$this->json()['messages'], $this->json()['earlier']], $address);
        }

        foreach ([6, 500] as $last) {
            $this->get('/api/assistant/fils/'.$thread.'?last='.$last);
            self::assertSame([$whole, false], [$this->json()['messages'], $this->json()['earlier']], 'rien avant : '.$last);
        }
    }

    public function testTheLastMessagesAreReadWithoutReadingTheRestOfTheThread(): void
    {
        $thread = $this->filled([...self::exchanges(40)]);
        $connection = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE '.DoctrineConversations::MESSAGES.' SET content = ? WHERE conversation = ? AND position < 40', ['illisible', $thread]);

        $this->get('/api/assistant/fils/'.$thread.'?last=4');
        self::assertSame(['Question 39', 'Réponse 39', 'Question 40', 'Réponse 40'], array_column($this->json()['messages'], 'text'), 'un ancien message illisible ne gêne pas : il n\'est pas lu');
        self::assertTrue($this->json()['earlier']);

        $this->expectException(\Doctrine\DBAL\Types\Exception\ValueNotConvertible::class);
        $this->service('test.conversations', Conversations::class)->messages($thread, 0, false);
    }

    public function testAnAnswerKeepsItsToolsItsChoicesAndItsImagesWhereverTheThreadIsCut(): void
    {
        $call = static fn (string $name, array $arguments = []): array => ['id' => 'c', 'name' => $name, 'arguments' => $arguments, 'signature' => null];
        $asked = $call(PersonQuestion::TOOL, ['question' => 'Encore ?', 'choices' => ['Oui', 'Non']]);
        $many = array_fill(0, 150, [MessageRole::Tool, ['call' => $call('look_up'), 'result' => 'Vu.']]);
        $thread = $this->filled([
            ...self::exchanges(2),
            [MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Dessine un phare']]]],
            [MessageRole::Assistant, ['text' => 'Je regarde.', 'calls' => [$call('look_up')]]],
            [MessageRole::Tool, ['call' => $call(KeptImage::TOOL), 'result' => KeptImage::told('/images/phare.png')]],
            ...$many,
            [MessageRole::Tool, ['call' => $asked, 'result' => 'Question posée.']],
            [MessageRole::Assistant, ['text' => 'Voici le phare. Encore ?', 'calls' => []]],
        ]);
        $this->get('/api/assistant/fils/'.$thread);
        $whole = $this->json()['messages'];
        self::assertCount(7, $whole);

        for ($last = 1; $last <= 8; ++$last) {
            $this->get('/api/assistant/fils/'.$thread.'?last='.$last);
            self::assertSame([\array_slice($whole, -$last), $last < 7], [$this->json()['messages'], $this->json()['earlier']], 'coupé à '.$last);
        }

        $answer = $whole[6];
        self::assertIsArray($answer);
        self::assertSame(['Oui', 'Non'], $answer['choices']);
        self::assertCount(151, $answer['trace']);
        self::assertCount(1, $answer['files'], 'l\'image dessinée');
    }

    public function testANumberOfLastMessagesOutOfBoundsOrUnreadableIsRefusedInASentence(): void
    {
        $thread = $this->filled([...self::exchanges(1)]);

        foreach (['last=0', 'last=-1', 'last=501', 'last=dix', 'last=2.5', 'last=', 'last[]=2'] as $asked) {
            foreach ([$thread, 'principal'] as $address) {
                $this->get('/api/assistant/fils/'.$address.'?'.$asked);
                self::assertSame([422, ApiController::NOT_A_LAST], [$this->code(), $this->json()['message'] ?? null], $address.' '.$asked);
            }
        }
    }

    public function testTheHtmlOfTheMessagesIsNotMadeForAnApplicationThatDrawsThemItself(): void
    {
        $chat = $this->service('test.chat', Chat::class);
        $thread = $chat->find($this->filled([...self::exchanges(2)]), 'anne') ?? throw new \LogicException();
        $screen = $this->service('test.chat_screen', ChatScreen::class);

        self::assertSame(['', '', '', ''], array_column($screen->bubblesOf($thread, false), 'html'));
        self::assertSame(['', ''], array_column($screen->lastBubbles($thread, 2)['bubbles'], 'html'));
        self::assertStringContainsString('<p>Réponse 2</p>', $screen->bubblesOf($thread)[3]->html);
    }

    /**
     * @return list<array{MessageRole, array<string, mixed>}>
     */
    private static function exchanges(int $count): array
    {
        $said = [];

        for ($i = 1; $i <= $count; ++$i) {
            $said[] = [MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Question '.$i]]]];
            $said[] = [MessageRole::Assistant, ['text' => 'Réponse '.$i, 'calls' => []]];
        }

        return $said;
    }

    /**
     * Le fil principal de la personne, rempli de ces messages.
     *
     * @param list<array{MessageRole, array<string, mixed>}> $said
     */
    private function filled(array $said): string
    {
        $this->get('/api/assistant/fils/principal');
        $thread = $this->json()['id'];
        self::assertIsString($thread);
        $messages = [];

        foreach ($said as $position => [$role, $content]) {
            $messages[] = new ConversationMessage(Uuid::v7()->toRfc4122(), $thread, $position, $role, $content, new \DateTimeImmutable());
        }

        $this->service('test.conversations', Conversations::class)->replaceFrom($thread, 0, $messages);

        return $thread;
    }

    public function testABodyThatIsNotJsonIsRefusedInASentence(): void
    {
        $this->browser->request('POST', '/api/assistant/fils', server: ['HTTP_SYNAPSE_CONTRACT' => '1', 'CONTENT_TYPE' => 'application/json'], content: 'pas du json');

        self::assertSame([400, ApiController::NOT_JSON], [$this->code(), $this->json()['message'] ?? null]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $uri, array $body): void
    {
        $this->browser->request('POST', $uri, server: ['HTTP_SYNAPSE_CONTRACT' => '1', 'CONTENT_TYPE' => 'application/json'], content: (string) json_encode($body));
    }

    private function get(string $uri): void
    {
        $this->browser->request('GET', $uri, server: ['HTTP_SYNAPSE_CONTRACT' => '1']);
    }

    private function code(): int
    {
        return $this->browser->getInternalResponse()->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $data = json_decode($this->browser->getInternalResponse()->getContent(), true);
        self::assertIsArray($data, $this->browser->getInternalResponse()->getContent());

        /* @var array<string, mixed> $data */
        return $data;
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
