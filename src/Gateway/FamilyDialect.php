<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\Thinking;
use ArnaudMoncondhuy\Synapse\UnsupportedCapability;
use ArnaudMoncondhuy\Synapse\Usage;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * Ce que chaque famille de modèles dit autrement : le réglage de la réflexion, ce que le
 * fournisseur fait lui-même, ce que la réponse d'un outil peut lui porter, et le relevé de ce
 * qu'elle a consommé.
 */
final class FamilyDialect
{
    public const string UNREADABLE_FILE = 'Le fichier « %s » ne peut pas être montré à ce modèle dans la réponse d\'un outil.';

    /**
     * Si la réponse d'un outil peut porter ce fichier jusqu'au modèle : Gemini n'y prend que des
     * images, Claude des images et des PDF.
     */
    public static function carriesInToolResult(Family $family, ContentInterface $file): bool
    {
        return match ($family) {
            Family::Gemini => $file instanceof Image,
            Family::Claude => $file instanceof Image || $file instanceof Document,
            Family::OpenAi => false,
        };
    }

    /** Ce qu'une réponse de Claude peut écrire au plus, quand l'appel ne le dit pas. */
    public const int CLAUDE_LONGEST_ANSWER = 16000;

    /**
     * Les réglages que la famille reçoit quand l'appel ne dit rien d'autre : Claude exige un plafond
     * d'écriture, que Symfony AI fixerait sinon à mille tokens, de quoi couper une réponse au milieu.
     *
     * @return array<string, mixed>
     */
    public static function defaultOptions(Family $family): array
    {
        return match ($family) {
            Family::Claude => [PlatformOptions::MAX_OUTPUT_TOKENS => self::CLAUDE_LONGEST_ANSWER],
            Family::Gemini, Family::OpenAi => [],
        };
    }

    /**
     * Les réglages à envoyer au fournisseur pour ce niveau de réflexion.
     *
     * @return array<string, mixed>
     */
    public static function thinkingOptions(Family $family, Thinking $level): array
    {
        return match ($family) {
            Family::Gemini => ['generationConfig' => ['thinkingConfig' => ['thinkingLevel' => $level->value]]],
            Family::Claude => Thinking::Minimal === $level
                ? ['thinking' => ['type' => 'disabled']]
                : ['thinking' => ['type' => 'adaptive'], 'output_config' => ['effort' => $level->value]],
            Family::OpenAi => [],
        };
    }

    /**
     * Le relevé du fournisseur, rangé en comptes disjoints.
     *
     * Gemini compte les tokens servis par le cache dans l'entrée ; Claude les compte à côté, en
     * séparant ce qui est lu du cache de ce qui y est écrit. Une porte compatible OpenAI compte le
     * cache dans l'entrée, comme Gemini, et la réflexion dans la sortie.
     */
    public static function usage(Family $family, TokenUsageInterface $reported, int $searches = 0): Usage
    {
        $prompt = $reported->getPromptTokens() ?? 0;
        $output = $reported->getCompletionTokens() ?? 0;
        $thinking = $reported->getThinkingTokens() ?? 0;

        return match ($family) {
            Family::Gemini => new Usage(
                input: max(0, $prompt - ($reported->getCachedTokens() ?? 0)),
                cacheRead: $reported->getCachedTokens() ?? 0,
                output: $output,
                thinking: $thinking,
                searches: $searches,
            ),
            Family::Claude => new Usage(
                input: $prompt,
                cacheRead: $reported->getCacheReadTokens() ?? 0,
                cacheWrite: $reported->getCacheCreationTokens() ?? 0,
                output: $output,
                thinking: $thinking,
                searches: $searches,
            ),
            Family::OpenAi => new Usage(
                input: max(0, $prompt - ($reported->getCachedTokens() ?? 0)),
                cacheRead: $reported->getCachedTokens() ?? 0,
                output: max(0, $output - $thinking),
                thinking: $thinking,
            ),
        };
    }

    /**
     * Les outils du fournisseur à demander pour ces capacités.
     *
     * @param list<Capability> $capabilities
     *
     * @return array<string, mixed> les réglages à ajouter à l'appel
     *
     * @throws UnsupportedCapability
     */
    public static function capabilityOptions(Family $family, string $model, array $capabilities, ?string $voice = null): array
    {
        $tools = [];
        $options = [];

        foreach ($capabilities as $capability) {
            if ([Family::Gemini, Capability::ImageOutput] === [$family, $capability]) {
                $options['generationConfig']['responseModalities'] = ['TEXT', 'IMAGE'];

                continue;
            }

            if ([Family::Gemini, Capability::SpeechOutput] === [$family, $capability]) {
                $options['generationConfig']['responseModalities'] = ['AUDIO'];

                if (null !== $voice) {
                    $options['generationConfig']['speechConfig']['voiceConfig']['prebuiltVoiceConfig']['voiceName'] = $voice;
                }

                continue;
            }

            $tool = match ([$family, $capability]) {
                [Family::Gemini, Capability::WebSearch] => 'google_search',
                [Family::Gemini, Capability::PageReading] => 'url_context',
                [Family::Claude, Capability::WebSearch] => 'web_search',
                default => throw UnsupportedCapability::of($capability, $model),
            };
            $tools[$tool] = true;
        }

        return [] === $tools ? $options : $options + ['server_tools' => $tools];
    }

    /**
     * Si le fournisseur de cette famille sait faire cela lui-même.
     */
    public static function supports(Family $family, Capability $capability): bool
    {
        try {
            self::capabilityOptions($family, '', [$capability]);

            return true;
        } catch (UnsupportedCapability) {
            return false;
        }
    }

    /**
     * Combien de recherches sur internet le fournisseur a faites pendant l'appel.
     *
     * Claude les donne dans son relevé ; Gemini les nomme dans sa réponse, une par requête lancée.
     *
     * @param array<mixed>|null $raw la réponse brute, quand elle est entière
     */
    public static function searches(Family $family, ?TokenUsageInterface $reported, ?array $raw): int
    {
        if (Family::Claude === $family) {
            return $reported?->getToolTokens() ?? 0;
        }

        $searches = 0;
        $candidates = \is_array($raw['candidates'] ?? null) ? $raw['candidates'] : [];

        foreach ($candidates as $candidate) {
            $queries = \is_array($candidate) && \is_array($candidate['groundingMetadata'] ?? null) ? ($candidate['groundingMetadata']['webSearchQueries'] ?? []) : [];
            $searches += \is_array($queries) ? \count($queries) : 0;
        }

        return $searches;
    }
}
