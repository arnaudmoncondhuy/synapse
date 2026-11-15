<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Un faux modèle qui rejoue, dans l'ordre, des réponses écrites d'avance.
 *
 * Il compte ses appels : un test sait ainsi combien de fois le modèle a été sollicité.
 */
final class Script
{
    public int $calls = 0;

    /** @var list<string> ce que le modèle a reçu à chaque appel, consigne et messages, en JSON */
    public array $inputs = [];

    /** @var list<list<string>> les noms des outils offerts au modèle, à chaque appel */
    public array $offeredTools = [];

    /** @var list<ResultInterface> */
    private array $answers;

    public function __construct(ResultInterface ...$answers)
    {
        $this->answers = array_values($answers);
    }

    /**
     * Un appel resté muet jusqu'à la coupure de la connexion.
     */
    public static function stalls(): Outage
    {
        return new Outage();
    }

    public static function says(string $text, int $promptTokens = 0, int $completionTokens = 0): TextResult
    {
        $result = new TextResult($text);
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: $promptTokens, completionTokens: $completionTokens));

        return $result;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function calls(string $tool, array $arguments = [], int $promptTokens = 0, int $completionTokens = 0): ToolCallResult
    {
        $result = new ToolCallResult([new ToolCall('', $tool, $arguments)]);
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: $promptTokens, completionTokens: $completionTokens));

        return $result;
    }

    public function platform(): Platform
    {
        return MockPlatformFactory::createPlatform(function (Model $model, array|string|object $input, array $options): ResultInterface {
            $this->inputs[] = (string) json_encode($input, \JSON_UNESCAPED_UNICODE);

            $offered = [];
            foreach (\is_array($options['tools'] ?? null) ? $options['tools'] : [] as $tool) {
                $name = \is_array($tool) ? ($tool['function']['name'] ?? $tool['name'] ?? null) : null;
                if (\is_string($name)) {
                    $offered[] = $name;
                }
            }
            $this->offeredTools[] = $offered;

            $answer = $this->answers[$this->calls++] ?? throw new \LogicException('Le faux modèle a été appelé une fois de trop.');

            if ($answer instanceof Outage) {
                throw new TransportException('Idle timeout reached.');
            }

            return $answer;
        });
    }
}
