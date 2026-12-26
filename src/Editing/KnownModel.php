<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

/**
 * Un modèle que le paquet sait décrire : son nom chez le fournisseur, de quoi il sert, et ses prix
 * par million de tokens, datés comme ceux des réglages.
 */
final readonly class KnownModel
{
    public const string TEXT = 'text';

    public const string IMAGE = 'image';

    public const string VOICE = 'voice';

    /** Un modèle d'empreintes : il rend, pour un texte, la suite de nombres qui en dit le sens. */
    public const string EMBEDDING = 'embedding';

    /** Un modèle de Claude qui règle sa réflexion par l'effort et l'éteint par `disabled`. */
    public const string THINKING_DISABLED = 'disabled';

    /** Un modèle de Claude qui refuse `disabled` : il éteint sa réflexion par `between_tools`. */
    public const string THINKING_BETWEEN_TOOLS = 'between_tools';

    /** Un modèle de Claude qui réfléchit toujours : le moins qu'il puisse faire est l'effort faible. */
    public const string THINKING_ALWAYS = 'always';

    /**
     * Un modèle de Claude d'avant la réflexion adaptative : il réfléchit dans un budget de tokens,
     * sans effort, et ne réfléchit pas quand on ne lui demande rien.
     */
    public const string THINKING_BUDGET = 'budget';

    /** Ce qu'un modèle peut savoir faire, pour chaque marque, son nom lisible. */
    public const array ABILITIES = [
        'image' => 'lit les images',
        'pdf' => 'lit les PDF',
        'audio' => 'écoute l\'audio',
        'video' => 'regarde la vidéo',
        'tools' => 'utilise les outils',
        'thinking' => 'réfléchit',
        'structured' => 'répond en forme imposée',
    ];

    /**
     * Le dessin de chaque compétence, par son nom dans les icônes du paquet.
     */
    public const array ABILITY_ICONS = [
        'image' => 'eye',
        'pdf' => 'file-text',
        'audio' => 'audio-lines',
        'video' => 'video',
        'tools' => 'wrench',
        'thinking' => 'brain',
        'structured' => 'braces',
    ];

    /**
     * @param non-empty-string                                                                                                           $id         le nom du modèle, tel que le fournisseur le connaît
     * @param non-empty-string                                                                                                           $maker      qui l'a fait
     * @param 'claude'|'gemini'|'openai'                                                                                                 $family     la famille de ses réglages
     * @param self::TEXT|self::IMAGE|self::VOICE|self::EMBEDDING                                                                         $kind       ce qu'il produit
     * @param non-empty-list<array{since: string, input: float, output: float, cache_read?: float, cache_write?: float, search?: float}> $prices     par million de tokens (search : pour mille recherches sur internet), dans la monnaie $currency
     * @param ?string                                                                                                                    $note       ce qu'un prix ne dit pas
     * @param list<string>                                                                                                               $abilities  les clés de ABILITIES que le modèle sait faire ; vide : on ne sait pas
     * @param ?int                                                                                                                       $context    le nombre de tokens qu'on peut lui envoyer d'un coup, quand on le sait
     * @param ?string                                                                                                                    $retires    le jour (AAAA-MM-JJ) où le fournisseur le retire, quand il l'a annoncé
     * @param ?positive-int                                                                                                              $dimensions la longueur des empreintes d'un modèle d'empreintes, quand on la sait
     * @param ?self::THINKING_*                                                                                                          $thinking   la façon dont un modèle de Claude règle et éteint sa réflexion
     * @param 'USD'|'EUR'                                                                                                                $currency   la monnaie dans laquelle le fournisseur le facture
     * @param non-empty-string                                                                                                           $region     la région que ses réglages prennent au départ
     * @param ?non-empty-string                                                                                                          $platform   la seule plateforme qui le sert, quand il n'y en a qu'une ; nulle, celle des modèles de sa famille
     * @param bool                                                                                                                       $settled    si ses prix valent pour tout appel servi depuis $region ; faux, $note dit ce qui les fait varier
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $maker,
        public string $family,
        public string $kind,
        public array $prices,
        public ?string $note = null,
        public array $abilities = [],
        public ?int $context = null,
        public ?string $retires = null,
        public ?int $dimensions = null,
        public ?string $thinking = null,
        public string $currency = 'USD',
        public string $region = 'global',
        public ?string $platform = null,
        public bool $settled = true,
    ) {
    }

    /**
     * @return array<string, string> ce que le modèle sait faire : la clé de la compétence et son nom lisible
     */
    public function abilityLabels(): array
    {
        $labels = [];

        foreach ($this->abilities as $ability) {
            $labels[$ability] = self::ABILITIES[$ability] ?? $ability;
        }

        return $labels;
    }

    /**
     * Le nom du modèle en un mot, pour une ligne qui n'a pas la place du nom entier : sans le nom
     * de sa famille, sans son numéro de version ni ce qui suit une virgule ou une parenthèse
     * (« Claude Haiku 5.5 » devient « Haiku », « Gemini 3.5 Flash-Lite » devient « Flash-Lite »).
     */
    public function shortLabel(): string
    {
        $words = preg_split('/\s+/u', trim((string) preg_replace('/\s*[,(].*$/u', '', $this->label))) ?: [];
        $kept = array_values(array_filter($words, fn (string $word): bool => 1 !== preg_match('/^\d+(\.\d+)*$/', $word) && strtolower($word) !== $this->family));

        return [] === $kept ? $this->label : implode(' ', $kept);
    }

    /**
     * L'entrée des réglages pour ce modèle servi par la plateforme donnée.
     *
     * @return array<string, mixed>
     */
    public function entry(string $platform): array
    {
        $entry = ['model' => $this->id, 'platform' => $platform, 'family' => $this->family, 'region' => $this->region];

        if (self::VOICE === $this->kind) {
            $entry['voice'] = 'Sulafat';
        }

        if (null !== $this->retires) {
            $entry['retires'] = $this->retires;
        }

        $entry['prices'] = $this->datedPrices();

        return $entry;
    }

    /**
     * Ses prix, dans la forme des réglages : chacun avec sa monnaie.
     *
     * @return non-empty-list<array{currency: string, since: string, input: float, output: float, cache_read?: float, cache_write?: float, search?: float}>
     */
    public function datedPrices(): array
    {
        return array_map(fn (array $price): array => ['currency' => $this->currency] + $price, $this->prices);
    }
}
