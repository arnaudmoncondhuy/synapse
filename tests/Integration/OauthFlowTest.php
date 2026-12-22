<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\AddedServerRefused;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddedServerKeys;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddressGuard;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\GuardedHttpClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\McpHttpClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\OauthClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ServerConnections;
use ArnaudMoncondhuy\Synapse\Bridge\Security\SodiumSeal;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryAddedServers;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryToolChoices;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class OauthFlowTest extends TestCase
{
    private const string CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private SynapseTestKernel $kernel;

    private KernelBrowser $browser;

    /** @var list<string> les comptes au nom de qui le serveur MCP a été ouvert */
    private array $callers = [];

    /** @var list<string> */
    private array $bearers = [];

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
     * Les deux moitiés du paquet se parlent : une personne ajoute un serveur gardé par le serveur
     * OAuth d'une application, qui l'inscrit, lui demande son accord, donne un jeton et le renouvelle.
     */
    public function testAServerAddedByAPersonConnectsThroughTheOauthServerOfThePackage(): void
    {
        $clock = new MockClock();
        $guard = new AddressGuard(['http://localhost']);
        $http = new GuardedHttpClient(new MockHttpClient($this->forward(...)), $guard);
        $oauth = new OauthClient($http, $guard);
        $store = new InMemoryAddedServers();
        $keys = new AddedServerKeys($store, new SodiumSeal('secret'), $oauth, $clock);
        $connections = new ServerConnections($store, $keys, $guard, new McpHttpClient($http), $oauth, new InMemoryToolChoices(), $clock, application: 'Jumelle');
        $added = $connections->add('compte-3', 'Bureau', 'http://localhost/mcp');
        self::assertSame(AddedServerRefused::DENIED, $connections->test('compte-3', $added->id)->reason);

        $url = $connections->authorize('compte-3', $added->id, self::CALLBACK);

        $this->browser->loginUser(new InMemoryUser('anne@exemple.fr', 'x', ['ROLE_USER']));
        $screen = $this->browser->request('GET', $url);
        self::assertSame('Autoriser « Jumelle » ?', trim($screen->filter('h1')->text()));
        $this->browser->submit($screen->selectButton('Autoriser')->form());
        parse_str((string) parse_url((string) $this->browser->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $back);
        self::assertIsString($back['state'] ?? null);
        self::assertIsString($back['code'] ?? null);

        self::assertTrue($connections->complete('compte-3', $back['state'], $back['code'], \is_string($back['iss'] ?? null) ? $back['iss'] : null)->works());
        self::assertSame(['anne@exemple.fr'], $this->callers, 'le jeton agit au nom de la personne qui a donné son accord là-bas');

        $first = $this->bearers[0];
        $clock->sleep(10 * 365 * 86_400);
        self::assertTrue($connections->test('compte-3', $added->id)->works());
        self::assertNotSame($first, $this->bearers[\count($this->bearers) - 1], 'un jeton fini se renouvelle auprès du même serveur');
    }

    /**
     * L'application jointe par HTTP. Son point MCP, qu'un probe tient ici, répond en MCP dès que son
     * jeton est bon.
     *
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

        $body = \is_string($options['body'] ?? null) ? $options['body'] : '';
        parse_str(str_contains($server['CONTENT_TYPE'] ?? '', 'form') ? $body : '', $form);
        $this->browser->request($method, $url, $form, server: $server, content: $body);
        $response = $this->browser->getResponse();
        $message = json_decode($body, true);

        if (200 === $response->getStatusCode() && str_ends_with($url, '/mcp') && \is_array($message)) {
            if ('initialize' === $message['method']) {
                $this->callers[] = (string) self::json($response->getContent())['account'];
                $this->bearers[] = $server['HTTP_AUTHORIZATION'] ?? '';
            }

            return new MockResponse((string) json_encode(['jsonrpc' => '2.0', 'id' => $message['id'] ?? null, 'result' => ['protocolVersion' => '2025-06-18', 'tools' => []]]), ['response_headers' => ['Content-Type: application/json']]);
        }

        return new MockResponse((string) $response->getContent(), ['http_code' => $response->getStatusCode(), 'response_headers' => array_map(static fn (array $values): string => implode(', ', array_map(strval(...), $values)), $response->headers->all())]);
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
