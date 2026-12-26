<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Google\GoogleTokenHttpClient;
use ArnaudMoncondhuy\Synapse\CallPatience;
use ArnaudMoncondhuy\Synapse\Gateway\FailureReading;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ScriptedCredentials;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\FetchAuthTokenInterface;
use Google\Auth\HttpHandler\HttpClientCache;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GoogleTokenHttpClientTest extends TestCase
{
    /** @var list<string> */
    private array $sent = [];

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-17 10:00:00');
    }

    public function testALiveTokenIsKeptAndRenewedBeforeItExpires(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $credentials = new ScriptedCredentials([
            ['access_token' => 'premier', 'expires_at' => $now + 3600],
            ['access_token' => 'second', 'expires_at' => $now + 7200],
        ]);
        $client = $this->client($credentials);

        $client->request('POST', 'https://example.test/a');
        $this->clock->modify('+50 minutes');
        $client->request('POST', 'https://example.test/b');
        $this->clock->modify('+6 minutes');
        $client->request('POST', 'https://example.test/c');

        self::assertSame(['Bearer premier', 'Bearer premier', 'Bearer second'], $this->sent);
        self::assertSame(2, $credentials->fetched);
    }

    public function testATokenGivenWithItsLifetimeIsRenewedToo(): void
    {
        $credentials = new ScriptedCredentials([
            ['access_token' => 'premier', 'expires_in' => 3600],
            ['access_token' => 'second', 'expires_in' => 3600],
        ]);
        $client = $this->client($credentials);

        $client->request('POST', 'https://example.test/a');
        $this->clock->modify('+56 minutes');
        $client->request('POST', 'https://example.test/b');

        self::assertSame(['Bearer premier', 'Bearer second'], $this->sent);
    }

    public function testTheTokenReplacesTheKeyThePlatformWouldHaveSet(): void
    {
        $client = $this->client(new ScriptedCredentials([['access_token' => 'google', 'expires_in' => 3600]]));

        $client->request('POST', 'https://example.test/a', ['auth_bearer' => 'cle-fixe']);

        self::assertSame(['Bearer google'], $this->sent);
    }

    public function testAClientWithOtherOptionsKeepsTheToken(): void
    {
        $client = $this->client(new ScriptedCredentials([['access_token' => 'google', 'expires_in' => 3600]]))->withOptions(['timeout' => 5]);

        $client->request('POST', 'https://example.test/a');

        self::assertSame(['Bearer google'], $this->sent);
    }

    public function testNoRequestLeavesWithoutAToken(): void
    {
        $client = $this->client(new ScriptedCredentials([['access_token' => '']]));

        $this->expectException(\RuntimeException::class);
        $client->request('POST', 'https://example.test/a');
    }

    public function testARequestSentDuringAPatienceWaitsNoLongerThanItAllows(): void
    {
        $patience = new CallPatience();
        $limits = [];
        $client = new GoogleTokenHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$limits): MockResponse {
            $limits[] = [$options['timeout'] ?? null, $options['max_duration'] ?? null];

            return new MockResponse('{}');
        }), new ScriptedCredentials([['access_token' => 'jeton', 'expires_at' => $this->clock->now()->getTimestamp() + 3600]]), $this->clock, $patience);

        $patience->during(20.0, static fn () => $client->request('POST', 'https://example.test/voix', ['timeout' => 60]));
        $client->request('POST', 'https://example.test/texte', ['timeout' => 60]);

        self::assertSame([20.0, 20.0], $limits[0], 'au plus vingt secondes, en tout comme entre deux morceaux');
        self::assertSame(60.0, (float) $limits[1][0], 'hors de la patience, le délai du client');
        self::assertNotSame(20.0, $limits[1][1]);
    }

    /**
     * @param class-string<\Throwable> $class
     */
    #[DataProvider('refusals')]
    public function testARefusedTokenOrAnUnreachableGoogleIsReadAsTheFailureOfAProvider(\Closure $google, ProviderFailure $reason, string $class): void
    {
        $asked = [];
        HttpClientCache::setHttpClient(new Client(['handler' => HandlerStack::create(static function (RequestInterface $request, array $options) use ($google, &$asked): PromiseInterface {
            $asked[] = $options['timeout'] ?? null;

            return $google($request);
        })]));

        try {
            $this->client(self::account())->request('POST', 'https://example.test/a');
            self::fail('Sans jeton, rien ne part.');
        } catch (\Throwable $failure) {
            self::assertInstanceOf($class, $failure);
            self::assertSame($reason, FailureReading::of($failure));
            self::assertFalse(FailureReading::cutAfterSending($failure), 'rien n\'est parti chez le modèle');
            self::assertNull($failure->getPrevious());
            self::assertStringNotContainsString('PRIVATE KEY', print_r($failure->getTrace(), true));
        } finally {
            HttpClientCache::setHttpClient(null);
        }

        self::assertSame([], $this->sent);
        self::assertSame([10.0], $asked);
    }

    /**
     * @return iterable<string, array{\Closure, ProviderFailure, class-string<\Throwable>}>
     */
    public static function refusals(): iterable
    {
        $says = static fn (int $status, string $body = '{"error":"invalid_grant"}'): \Closure => static fn (): PromiseInterface => self::says($status, $body);

        yield 'compte révoqué' => [$says(400), ProviderFailure::Denied, AuthenticationException::class];
        yield '401' => [$says(401), ProviderFailure::Denied, AuthenticationException::class];
        yield '403' => [$says(403, 'pas du JSON'), ProviderFailure::Denied, AuthenticationException::class];
        yield 'trop de demandes' => [$says(429), ProviderFailure::RateLimited, RateLimitExceededException::class];
        yield 'demande restée sans réponse' => [$says(408), ProviderFailure::Unreachable, TransportException::class];
        yield 'renvoi ailleurs, par un portail ou un proxy' => [$says(302), ProviderFailure::Unreachable, TransportException::class];
        yield 'panne' => [$says(503), ProviderFailure::Unavailable, ServerException::class];
        yield 'réponse illisible' => [$says(200, '<html>'), ProviderFailure::Unavailable, ServerException::class];
        yield 'réponse sans jeton' => [$says(200, '{}'), ProviderFailure::Unavailable, ServerException::class];
        yield 'coupure' => [static fn (RequestInterface $request): PromiseInterface => Create::rejectionFor(new ConnectException('Operation timed out', $request)), ProviderFailure::Unreachable, TransportException::class];
    }

    public function testAnAccountThatCannotSignIsReadAsARefusedAccess(): void
    {
        try {
            $this->client(new ServiceAccountCredentials('portée', ['client_email' => 'a@b.test', 'private_key' => 'SECRET']))->request('POST', 'https://example.test/a');
            self::fail('Sans signature, aucun jeton.');
        } catch (AuthenticationException $failure) {
            self::assertSame(ProviderFailure::Denied, FailureReading::of($failure));
            self::assertStringNotContainsString('SECRET', $failure.print_r($failure->getTrace(), true));
        }
    }

    public function testTheTokenIsAskedWithinThePatienceOfTheCallAndTheRequestKeepsWhatIsLeft(): void
    {
        $patience = new CallPatience();
        $limits = [];
        HttpClientCache::setHttpClient(new Client(['handler' => HandlerStack::create(function (RequestInterface $request, array $options) use (&$limits): PromiseInterface {
            $limits[] = $options['timeout'] ?? null;
            $this->clock->sleep(2);

            return self::says(200, '{"access_token":"jeton","expires_in":3600}');
        })]));
        $client = new GoogleTokenHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$limits): MockResponse {
            $limits[] = $options['max_duration'] ?? null;

            return new MockResponse('{}');
        }), self::account(), $this->clock, $patience);

        try {
            $patience->during(5.0, static fn () => $client->request('POST', 'https://example.test/voix'));
        } finally {
            HttpClientCache::setHttpClient(null);
        }

        self::assertSame([5.0, 3.0], $limits);
    }

    private static function says(int $status, string $body): PromiseInterface
    {
        return Create::promiseFor(new Response($status, [], $body));
    }

    private static function account(): ServiceAccountCredentials
    {
        static $pem = null;

        if (null === $pem) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
            self::assertNotFalse($key);
            openssl_pkey_export($key, $pem);
        }

        return new ServiceAccountCredentials('portée', ['client_email' => 'a@b.test', 'private_key' => $pem]);
    }

    private function client(FetchAuthTokenInterface $credentials): GoogleTokenHttpClient
    {
        return new GoogleTokenHttpClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            /* @var array{normalized_headers: array<string, list<string>>} $options */
            $this->sent[] = substr($options['normalized_headers']['authorization'][0] ?? '', \strlen('Authorization: '));

            return new MockResponse('{}');
        }), $credentials, $this->clock);
    }
}
