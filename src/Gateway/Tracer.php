<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\CallTrace;
use ArnaudMoncondhuy\Synapse\CallTraces;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\SecretMask;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Écrit la trace de chaque appel : ce que la porte a envoyé, ce qui est revenu, et l'échange tel
 * qu'un client HTTP tracé l'a vu passer.
 *
 * Les secrets y sont masqués, les octets des fichiers remplacés par leur sorte et leur taille, et
 * chaque texte borné. Les traces plus vieilles que leur durée de garde s'effacent au passage, une
 * fois par heure au plus. Une trace qui ne s'écrit pas ne gêne jamais l'appel.
 */
final class Tracer implements ResetInterface
{
    /** La longueur au-delà de laquelle un texte de la trace est coupé. */
    public const int MAX_LENGTH = 200_000;

    /** Une suite base64 plus longue que ceci est le contenu d'un fichier, pas du texte. */
    private const int BINARY_RUN = 512;

    private ?TraceDraft $current = null;

    private ?\DateTimeImmutable $purgedAt = null;

    public function __construct(
        private readonly CallTraces $traces,
        private readonly ClockInterface $clock,
        private readonly int $keepDays,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Ouvre la trace d'un appel qui part : c'est à elle qu'un client HTTP tracé confie ce qu'il voit.
     *
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     */
    public function begin(TraceDraft $draft, array|string|object $input, array $options): void
    {
        $draft->input = $input;
        $draft->options = $options;
        $this->current = $draft;
    }

    /**
     * Ce qu'un client HTTP tracé voit partir, confié à l'appel en cours.
     */
    public function current(): ?TraceDraft
    {
        return $this->current;
    }

    /**
     * @param array<mixed>|null $raw la réponse brute décodée, quand aucun client tracé ne l'a vue passer
     */
    public function finish(string $callId, TraceDraft $draft, Outcome $outcome, ?array $raw): void
    {
        if ($this->current === $draft) {
            $this->current = null;
        }

        if (null === $draft->input) {
            return;
        }

        try {
            $this->traces->record($this->traceOf($callId, $draft, $outcome, $raw));
            $this->purge();
        } catch (\Throwable $failure) {
            $this->logger->warning('La trace d\'un appel n\'a pas pu s\'écrire.', ['exception' => $failure]);
        }
    }

    public function reset(): void
    {
        $this->current = null;
    }

    /**
     * @param array<mixed>|null $raw
     */
    private function traceOf(string $callId, TraceDraft $draft, Outcome $outcome, ?array $raw): CallTrace
    {
        $input = $draft->input;
        $system = null;
        $messages = [];

        if ($input instanceof MessageBag) {
            foreach ($input->getMessages() as $message) {
                if ($message instanceof SystemMessage) {
                    $content = $message->getContent();
                    $system = self::clean($content instanceof Template ? $content->getTemplate() : $content);

                    continue;
                }

                $messages[] = self::messageOf($message);
            }
        } elseif (\is_string($input)) {
            $messages[] = ['role' => 'user', 'text' => self::clean($input), 'files' => 0, 'tool' => null];
        } elseif (\is_array($input)) {
            foreach ($input as $text) {
                if (\is_string($text)) {
                    $messages[] = ['role' => 'user', 'text' => self::clean($text), 'files' => 0, 'tool' => null];
                }
            }
        }

        [$answer, $toolCalls] = self::answerOf($draft);
        $response = null;

        if (null !== $draft->response && Outcome::Interrupted !== $outcome) {
            try {
                $response = $draft->response->getContent(false);
            } catch (\Throwable) {
                $response = null;
            }
        }

        if (null === $response && null !== $raw) {
            $response = json_encode($raw, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: null;
        }

        return new CallTrace(
            $callId,
            $this->clock->now(),
            $system,
            $messages,
            array_values(array_map(static fn (Tool $tool): array => [
                'name' => $tool->getName(),
                'description' => $tool->getDescription(),
                'parameters' => null === $tool->getParameters() ? null : self::json($tool->getParameters()),
            ], array_filter(\is_array($draft->options['tools'] ?? null) ? $draft->options['tools'] : [], static fn (mixed $tool): bool => $tool instanceof Tool))),
            null === $answer ? null : self::clean($answer),
            array_map(static fn (ToolCall $call): array => ['name' => $call->getName(), 'arguments' => self::clean(self::json($call->getArguments(), true))], $toolCalls),
            self::finishOf($raw, $response),
            null === $draft->request ? null : self::clean(self::readable($draft->request)),
            null === $response ? null : self::clean(self::readable($response)),
        );
    }

    /**
     * @return array{role: string, text: string, files: int, tool: ?string}
     */
    private static function messageOf(object $message): array
    {
        if ($message instanceof ToolCallMessage) {
            return ['role' => 'tool', 'text' => self::clean((string) $message->asText()), 'files' => \count(array_filter($message->getContent(), static fn (object $part): bool => $part instanceof File)), 'tool' => $message->getToolCall()->getName()];
        }

        if ($message instanceof AssistantMessage) {
            $asked = array_map(static fn (ToolCall $call): string => '→ '.$call->getName().' '.self::json($call->getArguments()), $message->hasToolCalls() ? $message->getToolCalls() : []);

            return ['role' => 'assistant', 'text' => self::clean(trim(($message->asText() ?? '')."\n".implode("\n", $asked))), 'files' => 0, 'tool' => null];
        }

        if ($message instanceof UserMessage) {
            $parts = $message->getContent();
            $text = implode("\n", array_map(static fn (Text $part): string => $part->getText(), array_values(array_filter($parts, static fn (object $part): bool => $part instanceof Text))));

            return ['role' => 'user', 'text' => self::clean($text), 'files' => \count($parts) - \count(array_filter($parts, static fn (object $part): bool => $part instanceof Text)), 'tool' => null];
        }

        return ['role' => 'autre', 'text' => '', 'files' => 0, 'tool' => null];
    }

    /**
     * @return array{?string, list<ToolCall>}
     */
    private static function answerOf(TraceDraft $draft): array
    {
        $result = $draft->result;

        if (null === $result) {
            return ['' === $draft->streamed ? null : $draft->streamed, $draft->streamedToolCalls];
        }

        return match (true) {
            $result instanceof TextResult => [$result->getContent(), []],
            $result instanceof ToolCallResult => [null, array_values($result->getContent())],
            $result instanceof MultiPartResult => [$result->asText(), array_values($result->asToolCallResult()?->getContent() ?? [])],
            default => [self::describe($result), []],
        };
    }

    private static function describe(ResultInterface $result): string
    {
        $content = $result->getContent();

        return \is_string($content) ? $content : new \ReflectionClass($result)->getShortName();
    }

    /**
     * Pourquoi le modèle s'est arrêté, dans les mots du fournisseur.
     *
     * @param array<mixed>|null $raw
     */
    private static function finishOf(?array $raw, ?string $response): ?string
    {
        $found = $raw['candidates'][0]['finishReason'] ?? $raw['stop_reason'] ?? $raw['choices'][0]['finish_reason'] ?? null;

        if (!\is_string($found) && null !== $response && preg_match_all('/"(?:stop_reason|finishReason|finish_reason)"\s*:\s*"([A-Za-z_]+)"/', $response, $all) > 0) {
            $found = $all[1][\count($all[1]) - 1];
        }

        return \is_string($found) ? mb_substr($found, 0, 64) : null;
    }

    /**
     * Un corps JSON remis en page, ou chaque événement d'une réponse en direct ; les octets d'un
     * fichier remplacés par leur taille. Un JSON compact ne se lit pas, et le masque des secrets
     * le prendrait d'un bloc pour une clé.
     */
    private static function readable(string $body): string
    {
        $body = preg_replace_callback('/[A-Za-z0-9+\/=]{'.self::BINARY_RUN.',}/', static fn (array $run): string => \sprintf('[fichier de %d octets]', intdiv(\strlen($run[0]) * 3, 4)), $body) ?? $body;
        $decoded = json_decode($body, true);

        if (\is_array($decoded)) {
            return self::json($decoded, true);
        }

        return preg_replace_callback('/^data: (\{.*\})$/m', static function (array $line): string {
            $event = json_decode($line[1], true);

            return \is_array($event) ? 'data: '.self::json($event, true) : $line[0];
        }, $body) ?? $body;
    }

    private static function clean(string $text): string
    {
        return SecretMask::cut(SecretMask::hide($text), self::MAX_LENGTH);
    }

    private static function json(mixed $value, bool $pretty = false): string
    {
        return json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | ($pretty ? \JSON_PRETTY_PRINT : 0)) ?: '';
    }

    private function purge(): void
    {
        $now = $this->clock->now();

        if (null !== $this->purgedAt && $this->purgedAt > $now->modify('-1 hour')) {
            return;
        }

        $this->purgedAt = $now;
        $this->traces->purge($now->modify(\sprintf('-%d days', $this->keepDays)));
    }
}
