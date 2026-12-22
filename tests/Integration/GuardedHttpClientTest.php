<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddressGuard;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\GuardedHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Le client gardé, sur de vraies connexions : il va où la garde a regardé, et nulle part ailleurs.
 */
final class GuardedHttpClientTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    private static int $port;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        self::$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $server = proc_open([\PHP_BINARY, '-S', '127.0.0.1:'.self::$port, \dirname(__DIR__).'/Fixture/hostile-server.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4'] + getenv());
        self::assertIsResource($server);
        self::$server = $server;

        for ($try = 0; $try < 100; ++$try) {
            if (false !== ($up = @fsockopen('127.0.0.1', self::$port))) {
                fclose($up);

                return;
            }

            usleep(50_000);
        }

        self::fail('Le serveur d\'essai ne démarre pas.');
    }

    public static function tearDownAfterClass(): void
    {
        if (null !== self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    /**
     * @return iterable<string, array{HttpClientInterface}>
     */
    public static function clients(): iterable
    {
        yield 'curl' => [new CurlHttpClient()];
        yield 'php' => [new NativeHttpClient()];
    }

    #[DataProvider('clients')]
    public function testTheConnectionGoesToTheVerifiedMachineWithoutAskingTheNameAgainNorPassingByAProxy(HttpClientInterface $client): void
    {
        $asked = 0;
        $guard = new AddressGuard([$this->origin()], static function () use (&$asked): array {
            ++$asked;

            return ['127.0.0.1'];
        });
        $proxy = $_SERVER['http_proxy'] ?? null;
        $_SERVER['http_proxy'] = 'http://127.0.0.1:1';

        try {
            self::assertSame('hôte ce-nom-n-existe-pas.invalid:'.self::$port, new GuardedHttpClient($client, $guard)->request('GET', $this->origin().'/')->getContent());
        } finally {
            unset($_SERVER['http_proxy']);

            if (null !== $proxy) {
                $_SERVER['http_proxy'] = $proxy;
            }
        }

        self::assertSame(1, $asked, 'le nom, inconnu du système, ne s\'est demandé qu\'à la garde');
    }

    #[DataProvider('clients')]
    public function testARedirectionIsNotFollowed(HttpClientInterface $client): void
    {
        $response = $this->guarded($client)->request('GET', $this->origin().'/redirect', ['max_redirects' => 5]);

        self::assertSame(302, $response->getStatusCode());
        self::assertStringNotContainsString('hôte', $response->getContent(false));
    }

    #[DataProvider('clients')]
    public function testAnAnswerTooBigOrTooLongIsCut(HttpClientInterface $client): void
    {
        $guarded = $this->guarded($client);

        try {
            $guarded->request('GET', $this->origin().'/big')->getContent(false);
            self::fail('Une réponse trop grande se coupe.');
        } catch (TransportExceptionInterface $cut) {
            self::assertStringContainsString('dépasse 100000 octets', $cut->getMessage());
        }

        $start = microtime(true);

        try {
            $guarded->request('GET', $this->origin().'/slow')->getContent(false);
            self::fail('Une réponse sans fin se coupe.');
        } catch (TransportExceptionInterface) {
            self::assertLessThan(3.0, microtime(true) - $start, 'la durée vaut pour tout l\'échange, pas pour chaque silence');
        }
    }

    private function guarded(HttpClientInterface $client): GuardedHttpClient
    {
        return new GuardedHttpClient($client, new AddressGuard([$this->origin()], static fn (): array => ['127.0.0.1']), 100_000, 1.0);
    }

    private function origin(): string
    {
        return 'http://ce-nom-n-existe-pas.invalid:'.self::$port;
    }
}
