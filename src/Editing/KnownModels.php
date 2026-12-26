<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\Thinking;

/**
 * La liste des modèles que le paquet sait décrire : leur nom chez le fournisseur, ce qu'ils savent
 * faire, et leurs prix publics par million de tokens, dans la monnaie où le fournisseur facture (en
 * EUR chez OVH, en USD ailleurs). Elle ne remplace pas les réglages :
 * elle propose des modèles à y ajouter, prix déjà remplis et datés, et complète ceux que le document
 * nomme sans dire leur famille ou leurs prix ({@see CatalogDefaults}). Un modèle absent de la liste
 * s'ajoute à la main, dans le document entier.
 *
 * Les compétences ne sont écrites que quand on les connaît : une liste vide veut dire « on ne
 * sait pas », pas « il ne sait rien faire ».
 */
final class KnownModels
{
    /** Le service d'OVH AI Endpoints servi par le paquet. */
    public const string OVH_PLATFORM = 'synapse.platform.ovh';

    private const string FULL_PRICE = 'Plein tarif : les promotions ne se comptent jamais, le coût affiché est un plafond.';

    private const string IMAGE_OUTPUT = 'La sortie est comptée par million de tokens d\'image.';

    private const array CLAUDE = ['image', 'pdf', 'tools', 'thinking', 'structured'];

    /** Ce que coûte, par rapport à l'entrée, un token que Claude écrit au cache pour cinq minutes. */
    private const float CLAUDE_CACHE_WRITE = 1.25;

    /** Ce que coûtent mille recherches sur internet faites par Claude. */
    private const float CLAUDE_SEARCH = 10.0;

    /** Ce que coûtent mille recherches Google faites par Gemini, au-delà des recherches offertes chaque mois. */
    private const float GEMINI_SEARCH = 14.0;

    private const array GEMINI_TEXT = ['image', 'pdf', 'audio', 'video', 'tools', 'thinking', 'structured'];

    /** Les fenêtres de lecture connues, en tokens, par modèle. */
    private const array CONTEXTS = [
        'claude-fable-5-2' => 1000000,
        'claude-fable-5-1' => 1000000,
        'claude-fable-5' => 1000000,
        'claude-opus-5-6' => 1000000,
        'claude-opus-5-5' => 1000000,
        'claude-opus-5' => 1000000,
        'claude-opus-4-8' => 1000000,
        'claude-opus-4-7' => 1000000,
        'claude-opus-4-6' => 1000000,
        'claude-opus-4-5' => 200000,
        'claude-sonnet-5-6' => 1000000,
        'claude-sonnet-5-5' => 1000000,
        'claude-sonnet-5' => 1000000,
        'claude-sonnet-4-6' => 1000000,
        'claude-haiku-5-5' => 1000000,
        'claude-haiku-4-5' => 200000,
        'gemini-4-carbon' => 1048576,
        'gemini-4-neon' => 1048576,
        'gemini-4-hydrogen' => 1048576,
        'gemini-helium' => 1048576,
        'gemini-3.8-flash' => 1048576,
        'gemini-3.7-flash' => 1048576,
        'gemini-3.6-flash' => 1048576,
        'gemini-3.5-flash' => 1048576,
        'gemini-3.5-flash-lite' => 1048576,
        'gemini-3.1-flash-lite' => 1048576,
        'gemini-3.1-pro-preview' => 1048576,
        'gemini-3-flash-preview' => 1048576,
        'gemini-3.1-flash-image' => 131072,
        'gemini-3.1-flash-lite-image' => 65536,
        'gemini-3-pro-image' => 65536,
        'gemini-nano-banana-3' => 131072,
        'gemini-nano-banana-2.1' => 131072,
        'gemini-embedding-2' => 8192,
        'gpt-oss-120b' => 131072,
        'gpt-oss-20b' => 131072,
        'DeepSeek-V4.1-Flash-1017' => 1048576,
        'Qwen3.8-27B' => 262144,
        'Qwen3.6-27B' => 262144,
        'Qwen3.5-397B-A17B' => 262144,
        'Qwen3.5-9B' => 262144,
        'qwen3.6-35b-a3b' => 262144,
        'qwen3-vl-30b-a3b' => 32768,
        'Qwen2.5-VL-72B-Instruct' => 32768,
        'Mistral-Small-3.2-24B-Instruct-2506' => 131072,
        'Meta-Llama-3_3-70B-Instruct' => 131072,
        'gemma-4-26b-a4b' => 262144,
        'nemotron3-omni-30b' => 131072,
        'nemotron3-nano-30b' => 262144,
        'laguna-xs-2.1' => 131072,
        'bge-m3' => 8192,
    ];

    /** Le jour où le fournisseur retire le modèle, quand il l'a annoncé. */
    private const array RETIREMENTS = [
        'claude-opus-4-5' => '2027-01-22',
        'gemini-3.7-flash' => '2027-01-28',
        'gemini-3.6-flash' => '2027-01-28',
        'Qwen3.6-27B' => '2027-02-10',
        'Qwen2.5-VL-72B-Instruct' => '2027-02-10',
        'Meta-Llama-3_3-70B-Instruct' => '2027-02-10',
    ];

    /** Les modèles de Claude qui prennent encore une température ; les autres refusent la demande. */
    private const array CLAUDE_WITH_TEMPERATURE = ['claude-opus-4-6', 'claude-opus-4-5', 'claude-sonnet-4-6', 'claude-haiku-4-5'];

    /** Les modèles de Gemini qui refusent une demande portant une température. */
    private const array GEMINI_WITHOUT_TEMPERATURE = ['gemini-nano-banana-3', 'gemini-nano-banana-2.1'];

    /** Les proportions d'image que certains modèles seulement servent. */
    private const array LONG_RATIOS = ['1:4', '4:1', '1:8', '8:1'];

    /** Les modèles qui dessinent sans servir {@see self::LONG_RATIOS}. */
    private const array WITHOUT_LONG_RATIOS = ['gemini-3-pro-image', 'gemini-3.1-flash-lite-image'];

    /** Les tailles d'image que sert chaque modèle qui dessine. */
    private const array IMAGE_SIZES = [
        'gemini-3.1-flash-image' => ['512', '1K', '2K', '4K'],
        'gemini-3.1-flash-lite-image' => ['1K'],
        'gemini-3-pro-image' => ['1K', '2K', '4K'],
        'gemini-nano-banana-3' => ['1K', '2K', '4K', '8K'],
        'gemini-nano-banana-2.1' => ['1K', '2K', '4K'],
    ];

    /** Les niveaux de réflexion que prend chaque modèle de Gemini qui ne les prend pas tous. */
    private const array THINKING_LEVELS = [
        'gemini-4-carbon' => [Thinking::Low, Thinking::Medium, Thinking::High],
        'gemini-4-neon' => [Thinking::Low, Thinking::Medium, Thinking::High],
        'gemini-4-hydrogen' => [Thinking::Low, Thinking::Medium, Thinking::High],
        'gemini-3.8-flash' => [Thinking::Low, Thinking::Medium, Thinking::High],
        'gemini-3.7-flash' => [Thinking::Low, Thinking::Medium, Thinking::High],
        'gemini-3.1-pro-preview' => [Thinking::Low, Thinking::Medium, Thinking::High],
        'gemini-3.1-flash-image' => [Thinking::Minimal, Thinking::High],
        'gemini-3.1-flash-lite-image' => [Thinking::Minimal, Thinking::High],
        'gemini-3-pro-image' => [Thinking::High],
        'gemini-nano-banana-3' => [Thinking::Minimal, Thinking::Medium, Thinking::High],
        'gemini-nano-banana-2.1' => [Thinking::Minimal, Thinking::Medium, Thinking::High],
    ];

    /** @var ?list<KnownModel> */
    private static ?array $all = null;

    /**
     * @return list<KnownModel>
     */
    public static function all(): array
    {
        return self::$all ??= [
            self::claude('claude-fable-5-2', 'Claude Fable 5.2', 8.0, 40.0, 0.20, self::CLAUDE, KnownModel::THINKING_ALWAYS),
            self::claude('claude-fable-5-1', 'Claude Fable 5.1', 10.0, 50.0, 0.25, self::CLAUDE, KnownModel::THINKING_ALWAYS),
            self::claude('claude-fable-5', 'Claude Fable 5', 10.0, 50.0, 1.0, self::CLAUDE, KnownModel::THINKING_ALWAYS),
            self::claude('claude-opus-5-6', 'Claude Opus 5.6', 4.0, 20.0, 0.20, self::CLAUDE, KnownModel::THINKING_ALWAYS),
            self::claude('claude-opus-5-5', 'Claude Opus 5.5', 4.0, 20.0, 0.20, self::CLAUDE, KnownModel::THINKING_ALWAYS),
            self::claude('claude-opus-5', 'Claude Opus 5', 5.0, 25.0, 0.50, self::CLAUDE, KnownModel::THINKING_DISABLED),
            self::claude('claude-opus-4-8', 'Claude Opus 4.8', 5.0, 25.0, 0.50, self::CLAUDE, KnownModel::THINKING_DISABLED),
            self::claude('claude-opus-4-7', 'Claude Opus 4.7', 5.0, 25.0, 0.50, self::CLAUDE, KnownModel::THINKING_DISABLED),
            self::claude('claude-opus-4-6', 'Claude Opus 4.6', 5.0, 25.0, 0.50, self::CLAUDE, KnownModel::THINKING_DISABLED),
            self::claude('claude-opus-4-5', 'Claude Opus 4.5', 5.0, 25.0, 0.50, self::CLAUDE, KnownModel::THINKING_BUDGET),
            self::claude('claude-sonnet-5-6', 'Claude Sonnet 5.6', 2.0, 10.0, 0.10, self::CLAUDE, KnownModel::THINKING_ALWAYS),
            self::claude('claude-sonnet-5-5', 'Claude Sonnet 5.5', 2.0, 10.0, 0.10, self::CLAUDE, KnownModel::THINKING_BETWEEN_TOOLS),
            self::claude('claude-sonnet-5', 'Claude Sonnet 5', 2.0, 10.0, 0.20, self::CLAUDE, KnownModel::THINKING_DISABLED),
            self::claude('claude-sonnet-4-6', 'Claude Sonnet 4.6', 3.0, 15.0, 0.30, self::CLAUDE, KnownModel::THINKING_DISABLED),
            self::claude('claude-haiku-5-5', 'Claude Haiku 5.5', 0.10, 0.50, 0.01, self::CLAUDE, KnownModel::THINKING_DISABLED, 'Ce prix vaut pour les demandes jusqu\'à 100 000 tokens ; au-delà, 0,50 USD en lecture et 2,50 USD en écriture.', settled: false),
            self::claude('claude-haiku-4-5', 'Claude Haiku 4.5', 1.0, 5.0, 0.10, self::CLAUDE, KnownModel::THINKING_BUDGET),

            self::gemini('gemini-4-carbon', 'Gemini 4 Carbon', KnownModel::TEXT, 4.0, 20.0, 0.20, self::GEMINI_TEXT, 'Prix depuis le 1er décembre 2026 (2 et 10 USD avant). Réservé aux clients professionnels vérifiés de certaines régions.'),
            self::gemini('gemini-4-neon', 'Gemini 4 Neon', KnownModel::TEXT, 3.0, 15.0, 0.15, self::GEMINI_TEXT),
            self::gemini('gemini-4-hydrogen', 'Gemini 4 Hydrogen', KnownModel::TEXT, 1.50, 7.50, 0.075, self::GEMINI_TEXT),
            self::gemini('gemini-helium', 'Gemini Helium', KnownModel::TEXT, 1.50, 7.50, 0.075, self::GEMINI_TEXT, 'Chez Vertex AI, seule la page des prix le cite : à essayer avant de le choisir.'),
            self::gemini('gemini-3.8-flash', 'Gemini 3.8 Flash', KnownModel::TEXT, 1.50, 7.50, 0.15, self::GEMINI_TEXT, self::FULL_PRICE),
            self::gemini('gemini-3.7-flash', 'Gemini 3.7 Flash', KnownModel::TEXT, 1.50, 7.50, 0.15, self::GEMINI_TEXT, self::FULL_PRICE),
            self::gemini('gemini-3.6-flash', 'Gemini 3.6 Flash', KnownModel::TEXT, 1.50, 7.50, 0.15, self::GEMINI_TEXT, self::FULL_PRICE),
            self::gemini('gemini-3.5-flash', 'Gemini 3.5 Flash', KnownModel::TEXT, 1.50, 9.0, 0.15, self::GEMINI_TEXT),
            self::gemini('gemini-3.5-flash-lite', 'Gemini 3.5 Flash-Lite', KnownModel::TEXT, 0.30, 2.50, 0.03, self::GEMINI_TEXT),
            self::gemini('gemini-3.1-flash-lite', 'Gemini 3.1 Flash-Lite', KnownModel::TEXT, 0.25, 1.50, 0.025, self::GEMINI_TEXT, 'Ce prix vaut pour le texte, les images et la vidéo ; l\'audio envoyé se paie 0,50 USD.', settled: false),
            self::gemini('gemini-3.1-pro-preview', 'Gemini 3.1 Pro (préversion)', KnownModel::TEXT, 2.0, 12.0, 0.20, self::GEMINI_TEXT, 'Ce prix vaut jusqu\'à 200 000 tokens ; au-delà, 4 USD en lecture et 18 USD en écriture.', settled: false),
            self::gemini('gemini-3-flash-preview', 'Gemini 3 Flash (préversion)', KnownModel::TEXT, 0.50, 3.0, 0.05, self::GEMINI_TEXT, 'Ce prix vaut pour le texte, les images et la vidéo ; l\'audio envoyé se paie 1 USD. Le prix de réponse vient de la page de l\'API Gemini : Vertex AI ne l\'écrit pas.', settled: false),
            self::gemini('gemini-3.1-flash-image', 'Gemini 3.1 Flash Image', KnownModel::IMAGE, 0.50, 60.0, 0.05, ['image', 'pdf', 'video', 'thinking'], self::IMAGE_OUTPUT),
            self::gemini('gemini-3.1-flash-lite-image', 'Gemini 3.1 Flash-Lite Image', KnownModel::IMAGE, 0.25, 30.0, 0.025, ['image', 'pdf', 'video', 'thinking'], self::IMAGE_OUTPUT),
            self::gemini('gemini-3-pro-image', 'Gemini 3 Pro Image', KnownModel::IMAGE, 2.0, 120.0, 0.20, ['image', 'pdf', 'thinking'], self::IMAGE_OUTPUT),
            self::gemini('gemini-nano-banana-3', 'Gemini Nano Banana 3', KnownModel::IMAGE, 1.50, 30.0, 0.15, ['image', 'pdf', 'video', 'thinking'], self::IMAGE_OUTPUT),
            self::gemini('gemini-nano-banana-2.1', 'Gemini Nano Banana 2.1', KnownModel::IMAGE, 1.50, 30.0, 0.15, ['image', 'pdf', 'video', 'thinking'], self::IMAGE_OUTPUT),
            self::gemini('gemini-3.8-flash-tts', 'Gemini 3.8 Flash, voix', KnownModel::VOICE, 1.0, 18.0, null, [], self::FULL_PRICE),
            self::gemini('gemini-3.8-flash-lite-tts', 'Gemini 3.8 Flash-Lite, voix', KnownModel::VOICE, 1.0, 12.0, null, [], self::FULL_PRICE),
            self::embedding('gemini-embedding-2', 'Gemini Embedding 2 (préversion), empreintes', 0.20, 3072, 'Il ne rédige rien : il rend l\'empreinte d\'un texte, pour chercher par le sens. Seul l\'envoi se paie : ce prix vaut pour le texte (une image se paie 0,45 USD, l\'audio 6,50 USD, la vidéo 12 USD par million de tokens).'),

            self::ovh('gpt-oss-120b', 'GPT-OSS 120B', 'openai', 0.08, 0.40, ['tools', 'thinking', 'structured']),
            self::ovh('gpt-oss-20b', 'GPT-OSS 20B', 'openai', 0.04, 0.15, ['tools', 'thinking', 'structured']),
            self::ovh('DeepSeek-V4.1-Flash-1017', 'DeepSeek V4.1 Flash', 'deepseek', 0.27, 1.08, ['image', 'tools', 'thinking', 'structured']),
            self::ovh('Qwen3.8-27B', 'Qwen 3.8 27B', 'qwen', 0.40, 2.70, ['image', 'tools', 'thinking', 'structured']),
            self::ovh('Qwen3.6-27B', 'Qwen 3.6 27B', 'qwen', 0.40, 2.70, ['image', 'tools', 'thinking', 'structured']),
            self::ovh('Qwen3.5-397B-A17B', 'Qwen 3.5 397B', 'qwen', 0.60, 3.60, ['image', 'tools', 'thinking', 'structured']),
            self::ovh('Qwen3.5-9B', 'Qwen 3.5 9B', 'qwen', 0.10, 0.15, ['image', 'tools', 'thinking', 'structured']),
            self::ovh('qwen3.6-35b-a3b', 'Qwen 3.6 35B', 'qwen', 0.17, 1.15, ['tools', 'thinking', 'structured']),
            self::ovh('qwen3-vl-30b-a3b', 'Qwen 3 VL 30B', 'qwen', 0.13, 0.50, ['image', 'tools', 'structured']),
            self::ovh('Qwen2.5-VL-72B-Instruct', 'Qwen 2.5 VL 72B', 'qwen', 0.91, 0.91, ['image', 'structured']),
            self::ovh('Mistral-Small-3.2-24B-Instruct-2506', 'Mistral Small 3.2', 'mistral', 0.09, 0.28, ['image', 'tools', 'structured']),
            self::ovh('Meta-Llama-3_3-70B-Instruct', 'Llama 3.3 70B', 'meta', 0.67, 0.67, ['tools', 'structured']),
            self::ovh('gemma-4-26b-a4b', 'Gemma 4 26B', 'google', 0.09, 0.35, ['tools', 'thinking', 'structured']),
            self::ovh('nemotron3-omni-30b', 'Nemotron 3 Omni 30B', 'nvidia', 0.16, 0.49, ['image', 'tools', 'thinking', 'structured']),
            self::ovh('nemotron3-nano-30b', 'Nemotron 3 Nano 30B', 'nvidia', 0.05, 0.20, ['tools', 'thinking', 'structured']),
            self::ovh('laguna-xs-2.1', 'Laguna XS 2.1', 'poolside', 0.05, 0.10, ['tools', 'thinking', 'structured']),
            new KnownModel('bge-m3', 'BGE-M3, empreintes', 'baai', 'openai', KnownModel::EMBEDDING, [['since' => '2026-01-01', 'input' => 0.01, 'output' => 0.0]], 'Il ne rédige rien : il rend l\'empreinte d\'un texte, pour chercher par le sens. Seul l\'envoi se paie.', [], self::CONTEXTS['bge-m3'], dimensions: 1024, currency: 'EUR', region: 'eu', platform: self::OVH_PLATFORM),
        ];
    }

    /**
     * Si ce modèle réfléchit avant toute réponse, même quand on lui en demande le moins possible :
     * sa réflexion prend alors sa place sous le plafond d'écriture.
     */
    public static function alwaysThinks(string $id): bool
    {
        return KnownModel::THINKING_ALWAYS === self::find($id)?->thinking;
    }

    /**
     * Si ce modèle prend une température. Un modèle de Claude absent de la liste est cru la
     * refuser, comme tous les récents ; un autre est cru la prendre.
     */
    public static function takesTemperature(Family $family, string $id): bool
    {
        return match ($family) {
            Family::Claude => \in_array($id, self::CLAUDE_WITH_TEMPERATURE, true),
            Family::Gemini => !\in_array($id, self::GEMINI_WITHOUT_TEMPERATURE, true),
            Family::OpenAi => true,
        };
    }

    /**
     * Le niveau de réflexion que ce modèle reçoit quand on lui demande celui-là : le même s'il le
     * prend, sinon le plus proche en dessous, sinon le plus bas qu'il prenne. Un modèle dont les
     * niveaux ne sont pas écrits est cru les prendre tous.
     */
    public static function closestThinking(string $id, Thinking $asked): Thinking
    {
        $taken = self::THINKING_LEVELS[$id] ?? Thinking::cases();
        $closest = $taken[0];

        foreach (Thinking::cases() as $level) {
            if (\in_array($level, $taken, true)) {
                $closest = $level;
            }

            if ($level === $asked) {
                break;
            }
        }

        return $closest;
    }

    /**
     * Si ce modèle dessine à cette taille ; un modèle dont les tailles ne sont pas écrites est cru
     * capable.
     */
    public static function drawsAt(string $id, string $size): bool
    {
        return \in_array($size, self::IMAGE_SIZES[$id] ?? [$size], true);
    }

    /**
     * Si ce modèle dessine dans ces proportions ; un modèle absent de la liste est cru capable.
     */
    public static function drawsIn(string $id, string $ratio): bool
    {
        return !\in_array($id, self::WITHOUT_LONG_RATIOS, true) || !\in_array($ratio, self::LONG_RATIOS, true);
    }

    public static function find(string $id): ?KnownModel
    {
        foreach (self::all() as $model) {
            if ($model->id === $id) {
                return $model;
            }
        }

        return null;
    }

    /**
     * Si ce modèle, sous son nom chez le fournisseur, sait faire tout cela ; un modèle absent de la
     * liste, ou un modèle de texte dont les compétences ne sont pas écrites, est cru capable. Un
     * modèle connu qui dessine, parle ou rend des empreintes, sans compétence écrite, ne sait rien
     * de ce qu'une tâche peut demander.
     *
     * @param list<string> $needs des clés de {@see KnownModel::ABILITIES}
     */
    public static function mayDo(string $id, array $needs): bool
    {
        $known = self::find($id);
        $abilities = $known->abilities ?? [];

        if ([] === $abilities) {
            return null === $known || KnownModel::TEXT === $known->kind || [] === $needs;
        }

        return [] === array_diff($needs, $abilities);
    }

    /**
     * @param non-empty-string       $id
     * @param list<string>           $abilities
     * @param KnownModel::THINKING_* $thinking
     */
    private static function claude(string $id, string $label, float $input, float $output, float $cacheRead, array $abilities, string $thinking, ?string $note = null, bool $settled = true): KnownModel
    {
        return new KnownModel($id, $label, 'anthropic', 'claude', KnownModel::TEXT, [['since' => '2026-01-01', 'input' => $input, 'output' => $output, 'cache_read' => $cacheRead, 'cache_write' => $input * self::CLAUDE_CACHE_WRITE, 'search' => self::CLAUDE_SEARCH]], $note, $abilities, self::CONTEXTS[$id] ?? null, self::RETIREMENTS[$id] ?? null, thinking: $thinking, settled: $settled);
    }

    /**
     * Un modèle de texte d'OVH, hébergé en France. OVH ne publie aucun prix pour ce qui est lu du
     * cache : il se compte au prix de l'envoi.
     *
     * @param non-empty-string $id
     * @param non-empty-string $maker
     * @param list<string>     $abilities
     */
    private static function ovh(string $id, string $label, string $maker, float $input, float $output, array $abilities): KnownModel
    {
        return new KnownModel($id, $label, $maker, 'openai', KnownModel::TEXT, [['since' => '2026-01-01', 'input' => $input, 'output' => $output, 'cache_read' => $input]], null, $abilities, self::CONTEXTS[$id] ?? null, self::RETIREMENTS[$id] ?? null, currency: 'EUR', region: 'eu', platform: self::OVH_PLATFORM);
    }

    /**
     * @param non-empty-string $id
     * @param positive-int     $dimensions
     */
    private static function embedding(string $id, string $label, float $input, int $dimensions, string $note): KnownModel
    {
        return new KnownModel($id, $label, 'google', 'gemini', KnownModel::EMBEDDING, [['since' => '2026-01-01', 'input' => $input, 'output' => 0.0]], $note, [], self::CONTEXTS[$id] ?? null, self::RETIREMENTS[$id] ?? null, $dimensions);
    }

    /**
     * @param non-empty-string                                                           $id
     * @param KnownModel::TEXT|KnownModel::IMAGE|KnownModel::VOICE|KnownModel::EMBEDDING $kind
     * @param list<string>                                                               $abilities
     */
    private static function gemini(string $id, string $label, string $kind, float $input, float $output, ?float $cacheRead, array $abilities, ?string $note = null, bool $settled = true): KnownModel
    {
        $price = ['since' => '2026-01-01', 'input' => $input, 'output' => $output];

        if (null !== $cacheRead) {
            $price['cache_read'] = $cacheRead;
        }

        if (KnownModel::VOICE !== $kind) {
            $price['search'] = self::GEMINI_SEARCH;
        }

        return new KnownModel($id, $label, 'google', 'gemini', $kind, [$price], $note, $abilities, self::CONTEXTS[$id] ?? null, self::RETIREMENTS[$id] ?? null, settled: $settled);
    }
}
