<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Agent\OutsideText;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\McpHttpClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\RemoteMcpToolbox;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\RemoteServer;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Le serveur MCP de l'application, servi par le vrai paquet symfony/mcp-bundle, et lu par le
 * client MCP du paquet : les deux bouts se comprennent.
 */
final class McpServerTest extends TestCase
{
    private SynapseTestKernel $kernel;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->kernel = new SynapseTestKernel(withMcp: true);
        $this->kernel->boot();
        $manager = $this->kernel->getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $editor = $this->kernel->getContainer()->get('test.editor');
        self::assertInstanceOf(SettingsEditor::class, $editor);
        $editor->save(SynapseTestKernel::settings(), 'essai');
        $browser = $this->kernel->getContainer()->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $browser);
        $this->browser = $browser;
        $this->browser->disableReboot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testTheToolsOfTheAssistantAreServedByTheMcpBundleAndReadByTheMcpClientOfThePackage(): void
    {
        $remote = new RemoteMcpToolbox(
            new Toolbox([]),
            new McpHttpClient(new MockHttpClient($this->forward(...), 'http://localhost')),
            [new RemoteServer('moi', 'http://localhost/mcp', 'Moi', 'moi_')],
        );

        $names = array_map(static fn ($tool): string => $tool->getName(), $remote->getTools());
        self::assertContains('moi_look_up', $names, 'l\'outil de l\'assistant, servi par le serveur et lu par le client');

        $result = $remote->execute(new ToolCall('c1', 'moi_look_up', ['name' => 'Paul']))->getResult();

        self::assertInstanceOf(OutsideText::class, $result);
        self::assertSame('Fiche de Paul', $result->text);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function forward(string $method, string $url, array $options): MockResponse
    {
        $server = [];

        /** @var list<string> $headers */
        $headers = $options['headers'] ?? [];

        foreach ($headers as $header) {
            [$name, $value] = explode(':', $header, 2);
            $key = strtoupper(str_replace('-', '_', trim($name)));
            $server[\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = trim($value);
        }

        $this->browser->request($method, $url, server: $server, content: \is_string($options['body'] ?? null) ? $options['body'] : null);
        $response = $this->browser->getInternalResponse();
        $sent = [];

        foreach ($response->getHeaders() as $name => $values) {
            foreach ((array) $values as $value) {
                $sent[] = $name.': '.$value;
            }
        }

        return new MockResponse($response->getContent(), ['http_code' => $response->getStatusCode(), 'response_headers' => $sent]);
    }
}
