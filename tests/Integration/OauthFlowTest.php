<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class OauthFlowTest extends TestCase
{
    private const string CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private SynapseTestKernel $kernel;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->kernel = new SynapseTestKernel(withChat: true, withOauth: true);
        $this->kernel->boot();
        $browser = $this->kernel->getContainer()->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $browser);
        $this->browser = $browser;
        $this->browser->disableReboot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAConnectorRegistersItselfAsksThePersonAndThenCallsTheMcpServerInHerName(): void
    {
        $this->browser->request('POST', '/mcp');
        self::assertSame(401, $this->browser->getResponse()->getStatusCode());
        self::assertStringContainsString('resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"', (string) $this->browser->getResponse()->headers->get('WWW-Authenticate'));

        $this->browser->request('GET', '/.well-known/oauth-authorization-server');
        $server = self::json($this->browser->getResponse()->getContent());
        self::assertSame('http://localhost/oauth/authorize', $server['authorization_endpoint']);

        $this->browser->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['redirect_uris' => [self::CALLBACK], 'client_name' => 'Claude']));
        $client = self::json($this->browser->getResponse()->getContent());
        self::assertSame(201, $this->browser->getResponse()->getStatusCode());

        $verifier = bin2hex(random_bytes(32));
        $authorize = '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CALLBACK,
            'scope' => 'mcp',
            'state' => 'etat',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
        $this->browser->loginUser(new InMemoryUser('anne@exemple.fr', 'x', ['ROLE_USER']));
        $screen = $this->browser->request('GET', $authorize);
        self::assertSame(200, $this->browser->getResponse()->getStatusCode());
        self::assertSame('Autoriser « Claude » ?', trim($screen->filter('h1')->text()));

        $this->browser->submit($screen->selectButton('Autoriser')->form());
        $back = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::CALLBACK.'?', $back);
        parse_str((string) parse_url($back, \PHP_URL_QUERY), $query);
        self::assertSame('etat', $query['state'] ?? null);

        $this->browser->request('POST', '/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'client_secret' => $client['client_secret'],
            'redirect_uri' => self::CALLBACK,
            'code' => $query['code'] ?? '',
            'code_verifier' => $verifier,
        ]);
        $token = self::json($this->browser->getResponse()->getContent());
        self::assertIsString($token['access_token'] ?? null, (string) $this->browser->getResponse()->getContent());

        $this->browser->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token['access_token']]);
        self::assertSame(['account' => 'anne@exemple.fr', 'scopes' => ['mcp']], self::json($this->browser->getResponse()->getContent()));
    }

    public function testARefusalSendsTheConnectorBackWithoutACode(): void
    {
        $this->browser->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['redirect_uris' => [self::CALLBACK]]));
        $client = self::json($this->browser->getResponse()->getContent());
        $this->browser->loginUser(new InMemoryUser('anne@exemple.fr', 'x', ['ROLE_USER']));
        $screen = $this->browser->request('GET', '/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => self::CALLBACK, 'state' => 'etat', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']));

        $this->browser->submit($screen->selectButton('Refuser')->form());

        $back = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::CALLBACK.'?', $back);
        self::assertStringContainsString('error=access_denied', $back);
        self::assertStringNotContainsString('code=', $back);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string|false $content): array
    {
        $data = json_decode((string) $content, true);
        self::assertIsArray($data, (string) $content);

        /* @var array<string, mixed> $data */
        return $data;
    }
}
