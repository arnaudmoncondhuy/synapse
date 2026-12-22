<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Testing;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

/**
 * Une plateforme pour les tests d'une application : aucun appel ne part, chacun reçoit la phrase
 * suivante du script (la dernière se répète), et chaque appel est retenu avec le modèle demandé
 * et les outils proposés. Un {@see ToolCall} dans le script fait appeler cet outil au modèle.
 *
 * Elle remplace, dans l'environnement de test, le service que les réglages nomment :
 *
 *     when@test:
 *         services:
 *             ArnaudMoncondhuy\Synapse\Bridge\Testing\ScriptedPlatform:
 *                 arguments: ['Bonjour']
 *                 public: true
 *             synapse.platform.vertexai: '@ArnaudMoncondhuy\Synapse\Bridge\Testing\ScriptedPlatform'
 */
final class ScriptedPlatform implements PlatformInterface
{
    /** @var list<array{model: string, tools: list<string>}> */
    private array $calls = [];

    private readonly PlatformInterface $platform;

    /** @var non-empty-list<string|ToolCall> */
    private readonly array $replies;

    /**
     * @param string|non-empty-list<string|ToolCall> $replies les réponses, dans l'ordre
     * @param int                                    $tokens  ce que chaque appel compte en entrée, pour que sa dépense ne soit pas nulle
     */
    public function __construct(string|array $replies = 'Bonjour', private readonly int $tokens = 1_000)
    {
        $this->replies = \is_string($replies) ? [$replies] : $replies;
        $this->platform = new Platform(
            [new Provider('scripted', [new MockModelClient($this->reply(...))], [new MockResultConverter()], new FallbackModelCatalog())],
            new CatalogBasedModelRouter(),
        );
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        return $this->platform->invoke($model, $input, $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }

    /**
     * @return list<array{model: string, tools: list<string>}> les appels reçus, dans l'ordre
     */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function reply(Model $model, mixed $payload, array $options): ResultInterface
    {
        $this->calls[] = ['model' => $model->getName(), 'tools' => self::toolNames($options['tools'] ?? [])];
        $reply = $this->replies[min(\count($this->calls) - 1, \count($this->replies) - 1)];
        $usage = new TokenUsage(promptTokens: $this->tokens, completionTokens: 0);

        if (true === ($options['stream'] ?? false)) {
            return new StreamResult((static function () use ($reply, $usage): \Generator {
                yield $reply instanceof ToolCall ? new ToolCallComplete([$reply]) : new TextDelta($reply);
                yield $usage;
            })());
        }

        $result = $reply instanceof ToolCall ? new ToolCallResult([$reply]) : new TextResult($reply);
        $result->getMetadata()->add('token_usage', $usage);

        return $result;
    }

    /**
     * @return list<string>
     */
    private static function toolNames(mixed $tools): array
    {
        if (!\is_array($tools)) {
            return [];
        }

        $names = [];

        foreach ($tools as $tool) {
            $name = \is_array($tool) ? ($tool['function']['name'] ?? $tool['name'] ?? null) : (\is_object($tool) && method_exists($tool, 'getName') ? $tool->getName() : null);

            if (\is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
