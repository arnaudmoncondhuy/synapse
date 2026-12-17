<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\Text;
use ArnaudMoncondhuy\Synapse\Bridge\Http\LiveAnswer;
use ArnaudMoncondhuy\Synapse\Bridge\Http\Pulse;
use ArnaudMoncondhuy\Synapse\Bridge\Http\PulsingHttpClient;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PulseTest extends TestCase
{
    public function testTheClientBeatsAtEveryReadingAndKeepsWhatTheRequestAskedBefore(): void
    {
        $beats = 0;
        $pulse = new Pulse(0);
        $pulse->watch(static function () use (&$beats): void {
            ++$beats;
        });
        $before = 0;

        $response = new PulsingHttpClient(new MockHttpClient(new MockResponse(['ré', 'pon', 'se'])), $pulse)
            ->withOptions(['headers' => ['Authorization' => 'Bearer jeton']])
            ->request('POST', 'https://example.test/modele', ['on_progress' => static function () use (&$before): void {
                ++$before;
            }]);

        self::assertSame('réponse', $response->getContent());
        self::assertGreaterThanOrEqual(3, $beats);
        self::assertSame($beats, $before);
    }

    public function testOneSignOfLifePerGapAndNoneWhenNobodyListens(): void
    {
        $heard = 0;
        $slow = new Pulse(3600);
        $slow->beat();
        $slow->watch(static function () use (&$heard): void {
            ++$heard;
        });
        $slow->beat();

        self::assertSame(0, $heard);

        $fast = new Pulse(0);
        $fast->watch(static function () use (&$heard): void {
            ++$heard;
        });
        $fast->beat();
        $fast->forget();
        $fast->beat();

        self::assertSame(1, $heard);
    }

    public function testALongSilenceSendsASignOfLifeToTheBrowser(): void
    {
        $pulse = new Pulse(0);
        $live = (static function () use ($pulse): \Generator {
            yield new Text('Je ');
            $pulse->beat();
            yield new Text('cherche.');

            return new Answer(Ending::Answered, new TextResult('Je cherche.'), new MessageBag(), new MessageBag(), TestPurpose::Chat, new CallContext());
        })();

        $sent = '';
        ob_start(static function (string $chunk) use (&$sent): string {
            $sent .= $chunk;

            return '';
        });

        try {
            LiveAnswer::of($live, pulse: $pulse)->sendContent();
        } finally {
            ob_end_flush();
        }

        self::assertStringContainsString("\"Je \"}\n\n: ping\n\nevent: text", $sent);
        $pulse->beat();
        self::assertSame(1, substr_count($sent, ': ping'), 'la fin de la réponse referme l\'écoute');
    }
}
