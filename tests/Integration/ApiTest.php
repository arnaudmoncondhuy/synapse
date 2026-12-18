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
        self::assertSame(['maxFiles' => ChatController::MAX_FILES, 'maxBytes' => ChatController::MAX_BYTES, 'types' => ChatController::acceptedFormats()], $settings['files']);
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
