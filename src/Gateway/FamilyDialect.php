<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\Thinking;
use ArnaudMoncondhuy\Synapse\UnsupportedCapability;
use ArnaudMoncondhuy\Synapse\Usage;
use ArnaudMoncondhuy\Synapse\WebSource;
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
     * Les réglages de l'appel, son plafond d'écriture dit sous le nom commun
     * (`PlatformOptions::MAX_OUTPUT_TOKENS`) que chaque pont traduit dans les mots de son
     * fournisseur : `max_tokens` pour Claude, `generationConfig.maxOutputTokens` pour Gemini. Un
     * `max_tokens` donné par l'appel l'emporte sur le nom commun.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function canonicalOptions(array $options): array
    {
        if (!\array_key_exists('max_tokens', $options)) {
            return $options;
        }

        $options[PlatformOptions::MAX_OUTPUT_TOKENS] = $options['max_tokens'];
        unset($options['max_tokens']);

        return $options;
    }

    /** Les proportions d'image qu'un modèle au moins sert. */
    private const array IMAGE_RATIOS = ['1:1', '3:2', '2:3', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9', '1:4', '4:1', '1:8', '8:1'];

    /** Les tailles d'image qu'un modèle au moins sert. */
    private const array IMAGE_SIZES = ['512', '1K', '2K', '4K', '8K'];

    /**
     * Les réglages entiers de l'appel, ses options communes ({@see Gateway::TEMPERATURE},
     * {@see Gateway::IMAGE_RATIO}, {@see Gateway::IMAGE_SIZE}) dites dans les mots de la famille.
     * Une option que le modèle refuse est retirée, et ce que l'appel a écrit à la façon du
     * fournisseur l'emporte sur le nom commun.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException quand une option commune porte une valeur qui n'existe pas
     */
    public static function withCommonOptions(Family $family, string $model, array $options): array
    {
        $temperature = self::temperatureOf($options[Gateway::TEMPERATURE] ?? null);
        $ratio = self::imageWord('Les proportions d\'une image', $options[Gateway::IMAGE_RATIO] ?? null, self::IMAGE_RATIOS);
        $size = self::imageWord('La taille d\'une image', $options[Gateway::IMAGE_SIZE] ?? null, self::IMAGE_SIZES);
        unset($options[Gateway::TEMPERATURE], $options[Gateway::IMAGE_RATIO], $options[Gateway::IMAGE_SIZE]);

        $said = [];

        if (null !== $temperature && KnownModels::takesTemperature($family, $model)) {
            $said = match ($family) {
                Family::Gemini => ['generationConfig' => ['temperature' => $temperature]],
                Family::Claude => self::claudeTemperature($temperature, $options),
                Family::OpenAi => ['temperature' => $temperature],
            };
        }

        if (Family::Gemini === $family && self::asksForAnImage($options)) {
            $image = array_filter(['aspectRatio' => null !== $ratio && KnownModels::drawsIn($model, $ratio) ? $ratio : null, 'imageSize' => null !== $size && KnownModels::drawsAt($model, $size) ? $size : null], is_string(...));

            if ([] !== $image) {
                $said['generationConfig']['imageConfig'] = $image;
            }
        }

        return [] === $said ? $options : array_replace_recursive($said, $options);
    }

    /**
     * Claude s'arrête à 1, et refuse une température quand il réfléchit ou quand l'appel règle
     * aussi `top_p`.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function claudeTemperature(float $temperature, array $options): array
    {
        $thinking = \is_array($options['thinking'] ?? null) ? ($options['thinking']['type'] ?? 'disabled') : 'disabled';

        return 'disabled' !== $thinking || isset($options['top_p']) ? [] : ['temperature' => min(1.0, $temperature)];
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function asksForAnImage(array $options): bool
    {
        $modalities = \is_array($options['generationConfig'] ?? null) ? ($options['generationConfig']['responseModalities'] ?? null) : null;

        return \is_array($modalities) && \in_array('IMAGE', $modalities, true);
    }

    private static function temperatureOf(mixed $value): ?float
    {
        if (null === $value) {
            return null;
        }

        if ((!\is_int($value) && !\is_float($value)) || !($value >= 0 && $value <= 2)) {
            throw new \InvalidArgumentException('La température d\'un appel est un nombre de 0 à 2.');
        }

        return (float) $value;
    }

    /**
     * @param list<string> $words
     */
    private static function imageWord(string $what, mixed $value, array $words): ?string
    {
        if (null === $value || (\is_string($value) && \in_array($value, $words, true))) {
            return $value;
        }

        throw new \InvalidArgumentException(\sprintf('%s se dit par un de ces mots : %s.', $what, implode(', ', $words)));
    }

    /** Le plus petit budget de réflexion que Claude accepte, pour un modèle qui en prend un. */
    public const int SMALLEST_THINKING_BUDGET = 1024;

    /** Le budget de réflexion de chaque niveau, pour un modèle de Claude qui en prend un. */
    private const array THINKING_BUDGETS = ['low' => 2048, 'medium' => 4096, 'high' => 8192];

    /**
     * Les réglages à envoyer au fournisseur pour ce niveau de réflexion.
     *
     * Chaque modèle de Claude dit à sa façon une réflexion minimale, d'après le catalogue : la
     * plupart l'éteignent par `disabled`, Sonnet 5.5 refuse ce mot et veut `between_tools`, Opus
     * 5.5, Opus et Sonnet 5.6 et Fable réfléchissent toujours et ne descendent qu'à l'effort faible, les modèles d'avant
     * la réflexion adaptative prennent un budget de tokens et ne réfléchissent pas sans lui. Un
     * modèle que le catalogue ne connaît pas reçoit la forme la plus répandue.
     *
     * @param ?KnownModel::THINKING_* $form la façon dont le modèle règle sa réflexion, quand le catalogue la sait
     *
     * @return array<string, mixed>
     */
    public static function thinkingOptions(Family $family, Thinking $level, ?string $form = null): array
    {
        return match ($family) {
            Family::Gemini => ['generationConfig' => ['thinkingConfig' => ['thinkingLevel' => $level->value]]],
            Family::Claude => self::claudeThinking($level, $form ?? KnownModel::THINKING_DISABLED),
            Family::OpenAi => [],
        };
    }

    /**
     * Le budget de réflexion ramené sous le plafond d'écriture, que Claude exige plus grand : à la
     * moitié du plafond, et sans réflexion quand cette moitié est sous le plus petit budget.
     *
     * @param array<string, mixed> $options les réglages entiers de l'appel
     *
     * @return array<string, mixed>
     */
    public static function withThinkingBudgetUnderCeiling(array $options): array
    {
        $thinking = $options['thinking'] ?? null;
        $budget = \is_array($thinking) ? ($thinking['budget_tokens'] ?? null) : null;
        $ceiling = $options[PlatformOptions::MAX_OUTPUT_TOKENS] ?? null;

        if (!\is_int($budget) || !\is_int($ceiling) || $budget < $ceiling) {
            return $options;
        }

        if (intdiv($ceiling, 2) < self::SMALLEST_THINKING_BUDGET) {
            unset($options['thinking']);

            return $options;
        }

        $options['thinking']['budget_tokens'] = intdiv($ceiling, 2);

        return $options;
    }

    /**
     * @param KnownModel::THINKING_* $form
     *
     * @return array<string, mixed>
     */
    private static function claudeThinking(Thinking $level, string $form): array
    {
        if (KnownModel::THINKING_BUDGET === $form) {
            return Thinking::Minimal === $level ? [] : ['thinking' => ['type' => 'enabled', 'budget_tokens' => self::THINKING_BUDGETS[$level->value]]];
        }

        if (Thinking::Minimal !== $level) {
            return ['thinking' => ['type' => 'adaptive'], 'output_config' => ['effort' => $level->value]];
        }

        return match ($form) {
            KnownModel::THINKING_BETWEEN_TOOLS => ['thinking' => ['type' => 'between_tools'], 'output_config' => ['effort' => Thinking::Low->value]],
            KnownModel::THINKING_ALWAYS => ['output_config' => ['effort' => Thinking::Low->value]],
            default => ['thinking' => ['type' => 'disabled']],
        };
    }

    /**
     * Les réglages qui interdisent au modèle d'appeler un outil, les outils restant déclarés. Pour
     * Gemini, la clé `tool_config` est celle que les deux ponts posent à la racine de la demande,
     * où l'API de Gemini comme Vertex la lisent.
     *
     * @return array<string, mixed>
     */
    public static function noToolOptions(Family $family): array
    {
        return match ($family) {
            Family::Claude => ['tool_choice' => ['type' => 'none']],
            Family::Gemini => ['tool_config' => ['functionCallingConfig' => ['mode' => 'NONE']]],
            Family::OpenAi => ['tool_choice' => 'none'],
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

    /**
     * Les recherches sur internet que le fournisseur a lancées, quand il les nomme : Claude dans
     * ses appels à son outil de recherche, Gemini dans ce qui fonde sa réponse. Sans double.
     *
     * @param array<mixed>|null $raw la réponse brute entière
     *
     * @return list<string>
     */
    public static function queries(Family $family, ?array $raw): array
    {
        $queries = [];

        if (Family::Claude === $family) {
            foreach (\is_array($raw['content'] ?? null) ? $raw['content'] : [] as $block) {
                if (\is_array($block) && 'server_tool_use' === ($block['type'] ?? null) && 'web_search' === ($block['name'] ?? null) && \is_string($block['input']['query'] ?? null)) {
                    $queries[] = $block['input']['query'];
                }
            }
        }

        if (Family::Gemini === $family) {
            foreach (\is_array($raw['candidates'] ?? null) ? $raw['candidates'] : [] as $candidate) {
                $found = \is_array($candidate) && \is_array($candidate['groundingMetadata'] ?? null) && \is_array($candidate['groundingMetadata']['webSearchQueries'] ?? null) ? $candidate['groundingMetadata']['webSearchQueries'] : [];

                foreach ($found as $query) {
                    if (\is_string($query)) {
                        $queries[] = $query;
                    }
                }
            }
        }

        return array_values(array_unique(array_filter(array_map(trim(...), $queries), static fn (string $query): bool => '' !== $query)));
    }

    /**
     * Les pages que le fournisseur a trouvées en cherchant, quand il les nomme : Claude dans le
     * résultat de sa recherche, Gemini dans les morceaux qui fondent sa réponse. Seules les
     * adresses sûres restent.
     *
     * @param array<mixed>|null $raw la réponse brute entière, ou ce qu'un flux en a relevé
     *
     * @return list<WebSource>
     */
    public static function sources(Family $family, ?array $raw): array
    {
        $found = [];

        if (Family::Claude === $family) {
            foreach (\is_array($raw['content'] ?? null) ? $raw['content'] : [] as $block) {
                if (!\is_array($block) || 'web_search_tool_result' !== ($block['type'] ?? null) || !\is_array($block['content'] ?? null)) {
                    continue;
                }

                foreach ($block['content'] as $hit) {
                    if (\is_array($hit) && \is_string($hit['url'] ?? null)) {
                        $found[] = WebSource::safe($hit['url'], \is_string($hit['title'] ?? null) ? $hit['title'] : '');
                    }
                }
            }
        }

        if (Family::Gemini === $family) {
            foreach (\is_array($raw['candidates'] ?? null) ? $raw['candidates'] : [] as $candidate) {
                $chunks = \is_array($candidate) && \is_array($candidate['groundingMetadata'] ?? null) && \is_array($candidate['groundingMetadata']['groundingChunks'] ?? null) ? $candidate['groundingMetadata']['groundingChunks'] : [];

                foreach ($chunks as $chunk) {
                    $web = \is_array($chunk) && \is_array($chunk['web'] ?? null) ? $chunk['web'] : [];

                    if (\is_string($web['uri'] ?? null)) {
                        $found[] = WebSource::safe($web['uri'], \is_string($web['title'] ?? null) ? $web['title'] : '');
                    }
                }
            }
        }

        return WebSource::distinct(array_values(array_filter($found)));
    }
}
