<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Gateway;

use ArnaudMoncondhuy\Synapse\Gateway\AskedWait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * L'attente qu'un fournisseur demande quand son quota est atteint.
 */
final class AskedWaitTest extends TestCase
{
    /**
     * @param list<string> $headers
     */
    #[DataProvider('answers')]
    public function testTheWaitIsReadWhereverTheProviderWritesIt(string $body, array $headers, ?float $seconds): void
    {
        $response = new MockHttpClient(new MockResponse($body, ['http_code' => 429, 'response_headers' => $headers]))->request('POST', 'https://ia.test');

        self::assertSame($seconds, AskedWait::in($response, new \DateTimeImmutable('2026-12-17 10:00:00 UTC')));
    }

    /**
     * @return iterable<string, array{string, list<string>, ?float}>
     */
    public static function answers(): iterable
    {
        $google = '{"error":{"code":429,"details":[{"@type":"type.googleapis.com/google.rpc.QuotaFailure"},{"@type":"type.googleapis.com/google.rpc.RetryInfo","retryDelay":"23.5s"}]}}';

        yield 'des secondes' => ['{}', ['retry-after: 12'], 12.0];
        yield 'une date' => ['{}', ['retry-after: Thu, 17 Dec 2026 10:00:20 GMT'], 20.0];
        yield 'une date passée' => ['{}', ['retry-after: Thu, 17 Dec 2026 09:00:00 GMT'], 0.0];
        yield 'le délai de Google' => [$google, [], 23.5];
        yield 'le délai de Google dans un flux' => ['['.$google.']', [], 23.5];
        yield 'rien' => ['{"error":{"message":"Réessayer dans 40s"}}', [], null];
        yield 'illisible' => ['Trop de demandes', ['retry-after: bientôt'], null];
    }

    public function testAnotherFailureAsksForNoWait(): void
    {
        $now = new \DateTimeImmutable('2026-12-17 10:00:00 UTC');

        self::assertSame(7.0, AskedWait::of(new RateLimitExceededException(7), null, $now));
        self::assertNull(AskedWait::of(new RateLimitExceededException(), null, $now));
        self::assertNull(AskedWait::of(new ServerException(503), null, $now));
    }
}
