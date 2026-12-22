<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\UnfinishedAnswer;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;

/**
 * Ce qu'une réponse de Claude dit de sa fin, et le bloc de texte où elle écrit son JSON.
 *
 * @internal
 */
final class ClaudeAnswer
{
    /**
     * La fin d'une réponse qui n'est pas allée au bout, ou nul quand elle peut se lire. Une forme
     * imposée ne se lit qu'à une fin naturelle, et un outil ne se lance que quand le modèle s'est
     * arrêté pour lui : un appel coupé peut porter une valeur incomplète.
     */
    public static function cutBy(?string $stopReason, bool $formatted, bool $callsTools): ?string
    {
        return match (true) {
            null === $stopReason, 'tool_use' === $stopReason => null,
            UnfinishedAnswer::FORMAT_NOT_HELD === $stopReason, $callsTools => $stopReason,
            $formatted && 'end_turn' !== $stopReason => $stopReason,
            default => null,
        };
    }

    /**
     * La même question, posée à la réponse brute entière.
     *
     * @param array<mixed>|null $raw
     */
    public static function cut(?array $raw, bool $formatted): ?string
    {
        $stopReason = $raw['stop_reason'] ?? null;

        return self::cutBy(\is_string($stopReason) ? $stopReason : null, $formatted, [] !== self::blocks($raw, 'tool_use'));
    }

    /**
     * La réponse à une forme imposée, réduite au dernier de ses blocs de texte quand c'est lui qui
     * porte le JSON : ceux d'avant accompagnent un outil, et l'un d'eux pris pour la réponse la
     * rendrait fausse ou illisible. Nul quand il n'y a rien à retirer.
     *
     * @param array<mixed>|null    $raw
     * @param array<string, mixed> $options
     */
    public static function onLastText(DeferredResult $deferred, ?array $raw, array $options): ?DeferredResult
    {
        $texts = self::blocks($raw, 'text');
        $last = array_key_last($texts);

        if (null === $raw || null === $last || \count($texts) < 2 || !\is_string($texts[$last]['text'] ?? null) || !json_validate($texts[$last]['text'])) {
            return null;
        }

        /** @var array<int, mixed> $content */
        $content = $raw['content'];
        $raw['content'] = array_values(array_diff_key($content, array_diff_key($texts, [$last => true])));

        /* @var array<string, mixed> $raw */
        return new DeferredResult($deferred->getResultConverter(), new InMemoryRawResult($raw, object: $deferred->getRawResult()->getObject()), $options);
    }

    /**
     * @param array<mixed>|null $raw
     *
     * @return array<array-key, array<mixed>> les blocs de cette sorte, à leur place
     */
    private static function blocks(?array $raw, string $type): array
    {
        $blocks = \is_array($raw['content'] ?? null) ? array_filter($raw['content'], \is_array(...)) : [];

        return array_filter($blocks, static fn (array $block): bool => $type === ($block['type'] ?? null));
    }
}
