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

    public function testAnOpenModelIsCalledThroughTheOpenAiCompatibleDoorOfItsRegion(): void
    {
        $calls = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): JsonMockResponse {
            $calls[] = ['url' => $url, 'body' => json_decode((string) ($options['body'] ?? '{}'), true)];

            return new JsonMockResponse(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2]]);
        });
        $platforms = new VertexPlatforms('projet-test', $client);

        $result = $platforms->in('global')->invoke('openai/gpt-oss-120b-maas', new MessageBag(Message::ofUser('Bonjour')))->getResult();

        self::assertSame('ok', $result->getContent());
        self::assertSame('https://aiplatform.googleapis.com/v1/projects/projet-test/locations/global/endpoints/openapi/chat/completions', $calls[0]['url']);
        self::assertSame('openai/gpt-oss-120b-maas', $calls[0]['body']['model'] ?? null);
        self::assertSame('https://europe-west4-aiplatform.googleapis.com/v1/projects/projet-test/locations/europe-west4/endpoints/openapi', $platforms->openAddressIn('europe-west4'));
    }

    public function testARegionNeverLeadsTheKeyToAnotherMachine(): void
    {
        $platforms = new VertexPlatforms('projet-test', new MockHttpClient(static fn (): never => self::fail('Aucun appel ne part.')));

        foreach (['', 'europe-west9.pirate.example/a?b=', 'europe-west9.pirate.example#', 'europe-x@pirate.example/', 'europe-169.254.169.254/', "eu\n"] as $region) {
            foreach ([$platforms->in(...), $platforms->openAddressIn(...)] as $reach) {
                try {
                    $reach($region);
                    self::fail($region);
                } catch (\InvalidArgumentException $refused) {
                    self::assertStringContainsString('Une région de Vertex AI', $refused->getMessage());
                }
            }
        }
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
