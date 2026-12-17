<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Google\GoogleTokenHttpClient;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ScriptedCredentials;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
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

    private function client(ScriptedCredentials $credentials): GoogleTokenHttpClient
    {
        return new GoogleTokenHttpClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            /* @var array{normalized_headers: array<string, list<string>>} $options */
            $this->sent[] = substr($options['normalized_headers']['authorization'][0] ?? '', \strlen('Authorization: '));

            return new MockResponse('{}');
        }), $credentials, $this->clock);
    }
}
