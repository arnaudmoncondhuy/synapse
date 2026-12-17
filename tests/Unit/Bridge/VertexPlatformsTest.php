<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Google\GeminiCatalog;
use ArnaudMoncondhuy\Synapse\Bridge\Google\VertexPlatforms;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\VertexAi\Gemini\Model as GeminiModel;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class VertexPlatformsTest extends TestCase
{
    public function testEachModelIsCalledInTheRegionItsSettingsName(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$urls): JsonMockResponse {
            $urls[] = $url;

            return new JsonMockResponse(['candidates' => [['content' => ['parts' => [['text' => 'ok']]], 'finishReason' => 'STOP']]]);
        });
        $platforms = new VertexPlatforms('projet-test', $client);

        $platforms->in('eu')->invoke('gemini-4-hydrogen', new MessageBag(Message::ofUser('Bonjour')))->getResult();
        $platforms->in('global')->invoke('gemini-4-hydrogen', new MessageBag(Message::ofUser('Bonjour')))->getResult();

        self::assertStringContainsString('/projects/projet-test/locations/eu/publishers/google/models/gemini-4-hydrogen:', $urls[0]);
        self::assertStringContainsString('/projects/projet-test/locations/global/publishers/google/models/gemini-4-hydrogen:', $urls[1]);
        self::assertSame($platforms->in('EU'), $platforms->in('eu'), 'Une région se prépare une fois.');
    }

    public function testAGeminiModelTheLibraryDoesNotKnowYetIsServedAnyway(): void
    {
        $model = new GeminiCatalog()->getModel('gemini-9-inconnu');

        self::assertInstanceOf(GeminiModel::class, $model);
        self::assertSame('gemini-9-inconnu', $model->getName());
    }

    public function testANameThatIsNotGeminiIsStillRefused(): void
    {
        $this->expectException(ModelNotFoundException::class);

        new GeminiCatalog()->getModel('autre-chose');
    }
}
