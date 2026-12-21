<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\GestureReason;
use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Purpose;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * La forme écrite d'une réponse arrêtée sur des gestes : ce qu'il faut garder pour la reprendre,
 * une fois la conversation relue.
 *
 * @internal
 */
final class PausedAnswer
{
    /**
     * @param int $from la place du premier message que la réponse a ajouté au fil
     *
     * @return array<string, mixed>
     */
    public static function encode(Answer $answer, int $from): array
    {
        return [
            'from' => $from,
            'run' => $answer->run(),
            'pending' => array_map(static fn (PendingGesture $gesture): array => [
                'id' => $gesture->call->getId(),
                'name' => $gesture->call->getName(),
                'arguments' => $gesture->call->getArguments(),
                'signature' => $gesture->call->getSignature(),
                'description' => $gesture->description,
                'reason' => $gesture->reason->value,
            ], $answer->pending),
            'made' => $answer->made,
            'ended_by' => $answer->endedBy,
            'ended_text' => null === $answer->endedBy ? null : $answer->text(),
            'capabilities' => array_map(static fn (Capability $capability): string => $capability->value, $answer->capabilities),
            'tools' => $answer->tools,
        ];
    }

    /**
     * @param array<string, mixed> $paused
     */
    public static function from(array $paused): int
    {
        return \is_int($paused['from'] ?? null) ? $paused['from'] : 0;
    }

    /**
     * Les gestes en attente, par leur identifiant.
     *
     * @param array<string, mixed> $paused
     *
     * @return list<PendingGesture>
     */
    public static function pending(array $paused): array
    {
        $pending = [];

        foreach (\is_array($paused['pending'] ?? null) ? $paused['pending'] : [] as $gesture) {
            if (!\is_array($gesture)) {
                continue;
            }

            $arguments = \is_array($gesture['arguments'] ?? null) ? $gesture['arguments'] : [];
            $signature = $gesture['signature'] ?? null;
            $pending[] = new PendingGesture(
                new ToolCall((string) ($gesture['id'] ?? ''), (string) ($gesture['name'] ?? ''), $arguments, \is_string($signature) ? $signature : null),
                (string) ($gesture['description'] ?? ''),
                GestureReason::tryFrom((string) ($gesture['reason'] ?? '')) ?? GestureReason::Gesture,
            );
        }

        return $pending;
    }

    /**
     * @param array<string, mixed> $paused
     */
    public static function decode(array $paused, MessageBag $messages, MessageBag $asked, Purpose $purpose, CallContext $context): Answer
    {
        $endedBy = \is_string($paused['ended_by'] ?? null) ? $paused['ended_by'] : null;
        $endedText = \is_string($paused['ended_text'] ?? null) ? $paused['ended_text'] : null;
        $made = array_values(array_filter(\is_array($paused['made'] ?? null) ? $paused['made'] : [], \is_string(...)));
        $capabilities = array_values(array_filter(array_map(
            static fn (mixed $value): ?Capability => \is_string($value) ? Capability::tryFrom($value) : null,
            \is_array($paused['capabilities'] ?? null) ? $paused['capabilities'] : [],
        )));
        $tools = \is_array($paused['tools'] ?? null) ? array_values(array_filter($paused['tools'], \is_string(...))) : null;
        $run = \is_string($paused['run'] ?? null) && '' !== $paused['run'] ? $paused['run'] : null;

        return new Answer(
            Ending::AwaitingApproval,
            null === $endedText ? null : new TextResult($endedText),
            $messages,
            $asked,
            $purpose,
            null === $run ? $context : $context->withRun($run),
            self::pending($paused),
            $made,
            $endedBy,
            $capabilities,
            $tools,
        );
    }
}
