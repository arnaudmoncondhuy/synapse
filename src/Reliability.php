<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * D'où vient un fait, du plus fiable au moins fiable. Le code le tire des sortes de ses preuves
 * ({@see EvidenceKind}) ; le modèle ne le choisit jamais.
 *
 * - Person : la personne elle-même (ce qu'elle a dit, écrit ou accepté, un fait qu'elle a confirmé).
 * - Life : ce que l'assistant a déduit de sa vie (ce qu'elle a noté, ses habitudes).
 * - Others : ce qu'un autre raconte (un mail reçu, un document, une page trouvée sur internet). Un
 *   tel fait reste au plus probable tant que la personne ne l'a pas confirmé.
 */
enum Reliability: int
{
    case Person = 1;
    case Life = 2;
    case Others = 3;

    /**
     * Le rang que donnent ces preuves : la meilleure l'emporte ; sans preuve, le dernier.
     *
     * @param list<Evidence> $evidence
     */
    public static function of(array $evidence): self
    {
        $best = self::Others;

        foreach ($evidence as $proof) {
            if ($proof->rank->value < $best->value) {
                $best = $proof->rank;
            }
        }

        return $best;
    }

    /**
     * Le rang nommé dans une déclaration (« person », « life », « others »), ou nul.
     */
    public static function named(string $name): ?self
    {
        return match (strtolower(trim($name))) {
            'person' => self::Person,
            'life' => self::Life,
            'others' => self::Others,
            default => null,
        };
    }

    /** La certitude qu'un fait de ce rang peut porter : ce qu'un autre raconte n'est jamais sûr d'office. */
    public function cap(FactCertainty $certainty): FactCertainty
    {
        return self::Others === $this && FactCertainty::Sure === $certainty ? FactCertainty::Probable : $certainty;
    }

    public function label(): string
    {
        return match ($this) {
            self::Person => 'dit par la personne',
            self::Life => 'tiré de sa vie',
            self::Others => 'raconté par un autre',
        };
    }
}
