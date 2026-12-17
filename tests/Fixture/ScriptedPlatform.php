<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

/**
 * Une plateforme qui répond toujours la même phrase, pour un million de tokens envoyés.
 */
final class ScriptedPlatform
{
    public static function create(): Platform
    {
        $client = new MockModelClient(static function ($model, $payload, array $options): ResultInterface {
            if (true === ($options['stream'] ?? false)) {
                return new StreamResult((static function (): \Generator {
                    yield new TextDelta('Bonjour');
                    yield new TokenUsage(promptTokens: 1_000_000, completionTokens: 0);
                })());
            }

            $result = new TextResult('Bonjour');
            $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 1_000_000, completionTokens: 0));

            return $result;
        });

        return new Platform(
            [new Provider('scripted', [$client], [new MockResultConverter()], new FallbackModelCatalog())],
            new CatalogBasedModelRouter(),
        );
    }
}
