<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Http\StalledCallRelauncher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Un appel muet se renvoie tant que rien n'en est arrivé ; un appel qui a commencé de répondre
 * ne se renvoie jamais. Dans un faux client, un morceau vide vaut un silence.
 */
#[CoversClass(StalledCallRelauncher::class)]
final class StalledCallRelauncherTest extends TestCase
{
    public function testRelaunchesACallThatStaysSilentAndSaysSo(): void
    {
        $logger = new Said();
        $mock = new MockHttpClient([
            new MockResponse(['', 'trop tard']),
            new MockResponse('{"réponse":"à temps"}'),
        ]);

        $response = (new StalledCallRelauncher($mock, $logger, patience: 0))->request('POST', 'https://example.test/modele');

        self::assertSame('{"réponse":"à temps"}', $response->getContent());
        self::assertSame(2, $mock->getRequestsCount());
        self::assertCount(1, $logger->lines);
        self::assertStringContainsString('relance 1 sur 2', $logger->lines[0]);
    }

    /**
     * Ce qui est déjà arrivé a pu s'afficher : renvoyer l'appel le montrerait deux fois. Le
     * silence qui suit s'attend donc, sans relance.
     */
    public function testNeverRelaunchesACallThatHasStartedToAnswer(): void
    {
        $logger = new Said();
        $mock = new MockHttpClient([
            new MockResponse(['début', '', ' et fin']),
            new MockResponse('jamais demandé'),
        ]);

        $response = (new StalledCallRelauncher($mock, $logger, patience: 0))->request('POST', 'https://example.test/modele');

        self::assertSame('début et fin', $response->getContent());
        self::assertSame(1, $mock->getRequestsCount());
        self::assertSame([], $logger->lines);
    }

    /**
     * Au bout des relances, le dernier silence remonte comme une panne, ainsi qu'il l'aurait fait
     * sans elles.
     */
    public function testGivesUpAfterItsRelaunches(): void
    {
        $mock = new MockHttpClient([
            new MockResponse(['']),
            new MockResponse(['']),
            new MockResponse(['']),
        ]);

        $response = (new StalledCallRelauncher($mock, new Said(), patience: 0, lastPatience: 0))->request('POST', 'https://example.test/modele');

        try {
            $response->getContent();
            self::fail('Le silence du dernier essai devait remonter.');
        } catch (TransportExceptionInterface) {
            self::assertSame(1 + StalledCallRelauncher::RELAUNCHES, $mock->getRequestsCount());
        }
    }

    public function testACallIsNotRelaunchedDuringTheSilenceOfAModelThatThinks(): void
    {
        $patience = 0.0;
        $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$patience): MockResponse {
            $patience = (float) $options['timeout'];

            return new MockResponse('ok');
        });
        (new StalledCallRelauncher($mock, new Said()))->request('POST', 'https://example.test/modele')->getContent();

        self::assertGreaterThan(30.0, $patience, 'un fournisseur peut laisser trente secondes entre deux signes de vie');
    }
}

/**
 * Ce qui a été dit au journal, pour le relire.
 */
final class Said extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->lines[] = (string) $message;
    }
}
