<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\Step;
use ArnaudMoncondhuy\Synapse\Agent\Text;
use ArnaudMoncondhuy\Synapse\Bridge\Http\LiveAnswer;
use ArnaudMoncondhuy\Synapse\Bridge\Http\Pulse;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class LiveAnswerTest extends TestCase
{
    public function testTheBrowserReceivesStepsWordsAndTheEnd(): void
    {
        $live = (static function (): \Generator {
            yield new Step('Je regarde la fiche', 'look_up');
            yield new Text('Voici ');
            yield new Text('Paul.');

            return new Answer(Ending::Answered, new TextResult('Voici Paul.'), new MessageBag(), new MessageBag(), TestPurpose::Chat, new CallContext());
        })();

        $response = LiveAnswer::of($live, static fn (Answer $answer): array => ['conversation' => 'fil-1']);
        $sent = self::sent($response);

        self::assertSame('text/event-stream', $response->headers->get('Content-Type'));
        self::assertSame('no', $response->headers->get('X-Accel-Buffering'));
        self::assertSame(
            "event: step\ndata: {\"label\":\"Je regarde la fiche\",\"tool\":\"look_up\"}\n\n"
            ."event: text\ndata: {\"text\":\"Voici \"}\n\n"
            ."event: text\ndata: {\"text\":\"Paul.\"}\n\n"
            ."event: done\ndata: {\"ending\":\"answered\",\"text\":\"Voici Paul.\",\"pending\":[],\"made\":0,\"conversation\":\"fil-1\"}\n\n",
            $sent,
        );
    }

    public function testAnApplicationWithoutBrowserReceivesOneJsonLinePerEventAndAPingDuringASilence(): void
    {
        $pulse = new Pulse(0);
        $live = (static function () use ($pulse): \Generator {
            yield new Step('Je regarde la fiche', 'look_up');
            $pulse->beat();
            yield new Text('Voici');
            yield new Text('Voici Paul.', true);

            return new Answer(Ending::Answered, new TextResult('Voici Paul.'), new MessageBag(), new MessageBag(), TestPurpose::Chat, new CallContext());
        })();

        $response = LiveAnswer::lines($live, static fn (Answer $answer): array => ['conversation' => 'fil-1'], pulse: $pulse);
        $sent = self::sent($response);

        self::assertSame('application/x-ndjson', $response->headers->get('Content-Type'));
        self::assertSame(
            "{\"type\":\"step\",\"label\":\"Je regarde la fiche\",\"tool\":\"look_up\"}\n"
            ."{\"type\":\"ping\"}\n"
            ."{\"type\":\"text\",\"text\":\"Voici\"}\n"
            ."{\"type\":\"text\",\"text\":\"Voici Paul.\",\"fresh\":true}\n"
            ."{\"type\":\"done\",\"ending\":\"answered\",\"text\":\"Voici Paul.\",\"pending\":[],\"made\":0,\"conversation\":\"fil-1\"}\n",
            $sent,
        );
    }

    public function testAPersonWhoClosesThePageDoesNotStopTheAnswer(): void
    {
        $before = ignore_user_abort(false);

        try {
            self::sent(LiveAnswer::of((static function (): \Generator {
                yield new Text('…');

                return new Answer(Ending::Answered, new TextResult('…'), new MessageBag(), new MessageBag(), TestPurpose::Chat, new CallContext());
            })()));

            self::assertSame(1, ignore_user_abort());
        } finally {
            ignore_user_abort((bool) $before);
        }
    }

    public function testAFailureIsToldInASentenceThePersonCanRead(): void
    {
        $live = (static function (): \Generator {
            yield new Step(Step::THINKING);

            throw NoSettings::yet();
        })();

        self::assertStringEndsWith("event: error\ndata: {\"message\":\"".LiveAnswer::NOT_READY."\"}\n\n", self::sent(LiveAnswer::of($live)));
    }

    private static function sent(StreamedResponse $response): string
    {
        $sent = '';
        ob_start(static function (string $chunk) use (&$sent): string {
            $sent .= $chunk;

            return '';
        });

        try {
            $response->sendContent();
        } finally {
            ob_end_flush();
        }

        return $sent;
    }
}
