<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\EmbeddingResult;
use ArnaudMoncondhuy\Synapse\MemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\MemoryWords;
use ArnaudMoncondhuy\Synapse\Money;

/**
 * Des empreintes de la mémoire sans réseau ni coût, pour les tests d'une application : chaque mot
 * de trois lettres au moins (ses cinq premières, sans accents ni majuscules) allume une case parmi
 * les 256 premières, si bien que deux textes qui partagent des mots se ressemblent par le sens. Le
 * même texte rend toujours la même empreinte, de la longueur donnée.
 *
 * Elle garde ce qu'on lui a envoyé ({@see self::$sent}), pour qu'un test voie ce qui serait parti
 * chez le fournisseur, et peut échouer comme la porte : un plafond atteint
 * ({@see self::reachCeiling()}) ou une panne ({@see self::breakDown()}), jusqu'à
 * {@see self::recover()}.
 *
 * Dans `services_test.yaml` :
 *
 * ```yaml
 * ArnaudMoncondhuy\Synapse\Testing\ScriptedMemoryEmbeddings:
 *     public: true
 * ArnaudMoncondhuy\Synapse\MemoryEmbeddings: '@ArnaudMoncondhuy\Synapse\Testing\ScriptedMemoryEmbeddings'
 * ```
 */
final class ScriptedMemoryEmbeddings implements MemoryEmbeddings
{
    /** Le nom de modèle rendu avec chaque empreinte. */
    public const string MODEL = 'scripted-embedding';

    /** Les cases que les mots allument : le début de l'empreinte compte le plus, comme chez Gemini. */
    private const int CELLS = 256;

    /**
     * Ce qui est parti, dans l'ordre : le texte de chaque morceau, précédé de son titre et d'un saut
     * de ligne quand il en a un, et chaque recherche telle quelle.
     *
     * @var list<string>
     */
    public array $sent = [];

    /** Ce que lèvent les appels suivants, tant qu'il n'est pas remis à nul : rien ne part alors. */
    public ?\Throwable $failure = null;

    /**
     * @param int $dimensions la longueur des empreintes rendues : celle que la mémoire range (`synapse.memory.dimensions`)
     */
    public function __construct(
        public readonly int $dimensions = 3072,
    ) {
        if ($dimensions < 1) {
            throw new \InvalidArgumentException('La longueur d\'une empreinte est un nombre positif.');
        }
    }

    public function documents(string $account, array $texts): EmbeddingResult
    {
        $this->failIfAsked();
        $vectors = [];
        $length = 0;

        foreach ($texts as $text) {
            $sent = null === $text->title ? $text->text : $text->title."\n".$text->text;
            $this->sent[] = $sent;
            $vectors[] = self::vector($sent, $this->dimensions);
            $length += mb_strlen($sent);
        }

        return self::result($vectors, $length);
    }

    public function query(string $account, string $text): EmbeddingResult
    {
        $this->failIfAsked();
        $this->sent[] = $text;

        return self::result([self::vector($text, $this->dimensions)], mb_strlen($text));
    }

    /** Les appels suivants lèvent un plafond atteint : le rangement attend, la recherche se fait par les mots. */
    public function reachCeiling(): void
    {
        $this->failure = new CeilingReached('Le plafond du jour des empreintes est atteint (essai).');
    }

    /** Les appels suivants lèvent une panne du fournisseur. */
    public function breakDown(): void
    {
        $this->failure = new \RuntimeException('Le fournisseur des empreintes est en panne (essai).');
    }

    public function recover(): void
    {
        $this->failure = null;
    }

    /**
     * L'empreinte d'un texte, toujours la même, de longueur un.
     *
     * @return list<float>
     */
    public static function vector(string $text, int $dimensions = 3072): array
    {
        $dimensions = max(1, $dimensions);
        $cells = min($dimensions, self::CELLS);
        /** @var array<int, float> $lit */
        $lit = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $word = MemoryWords::fold($word);

            if (mb_strlen($word) >= 3) {
                $cell = crc32(mb_substr($word, 0, 5)) % $cells;
                $lit[$cell] = ($lit[$cell] ?? 0.0) + 1.0;
            }
        }

        // Sans aucun mot, une empreinte quand même, la même pour tous les textes vides de mots.
        $norm = [] === $lit ? 0.0 : sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $lit)));
        $vector = [];

        for ($cell = 0; $cell < $dimensions; ++$cell) {
            $vector[] = 0.0 === $norm ? (0 === $cell ? 1.0 : 0.0) : ($lit[$cell] ?? 0.0) / $norm;
        }

        return $vector;
    }

    private function failIfAsked(): void
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }
    }

    /**
     * @param non-empty-list<list<float>> $vectors
     */
    private static function result(array $vectors, int $length): EmbeddingResult
    {
        return new EmbeddingResult($vectors, self::MODEL, self::MODEL, intdiv($length, 4) + 1, Money::zero(Currency::Usd), Money::zero(Currency::Usd), 1);
    }
}
