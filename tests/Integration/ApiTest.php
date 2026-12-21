<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Bridge\Web\ApiController;
use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatController;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ApiTest extends TestCase
{
    private SynapseTestKernel $kernel;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->kernel = new SynapseTestKernel(withChat: true);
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
