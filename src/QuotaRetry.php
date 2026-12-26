<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Combien de fois un usage redemande le même modèle quand le quota de son fournisseur est atteint,
 * et combien de temps il attend avant chaque nouvel essai.
 *
 * La pause double à chaque essai, et s'allonge jusqu'à ce que le fournisseur demande d'attendre.
 * Une pause qui dépasserait la borne de l'appel n'est pas commencée : l'appel passe tout de suite à
 * son modèle de secours, ou échoue s'il n'en a pas.
 */
final readonly class QuotaRetry
{
    /** La borne d'un appel dont une personne attend la réponse, en secondes, quand l'usage n'en dit pas. */
    public const float WATCHED = 5.0;

    /** La borne d'un travail de fond, que personne n'attend ({@see CallContext::$background}). */
    public const float UNWATCHED = 60.0;

    /** La première pause, en secondes, quand l'usage n'en dit pas. */
    public const float FIRST_PAUSE = 1.5;

    /** Ce qu'un usage peut demander d'attendre en tout, au plus, en secondes. */
    public const float LONGEST = 120.0;

    /** L'erreur qu'écrit au journal un essai qui a trouvé le quota atteint, et qu'un autre a suivi. */
    public const string RETRIED = 'rate_limited_retried';

    /**
     * @param int    $times   les nouveaux essais d'un même modèle, au plus
     * @param float  $seconds la première pause, en secondes
     * @param ?float $longest l'attente de tout l'appel, au plus, tous modèles ensemble ; nul : la borne du paquet
     */
    public function __construct(
        public int $times,
        public float $seconds = self::FIRST_PAUSE,
        public ?float $longest = null,
    ) {
    }

    /**
     * La pause avant le prochain essai du même modèle, en secondes ; nulle quand il ne se réessaie plus.
     *
     * @param int    $tried   les nouveaux essais déjà faits de ce modèle
     * @param float  $waited  ce que l'appel a déjà attendu
     * @param ?float $asked   ce que le fournisseur demande d'attendre
     * @param bool   $watched si une personne attend la réponse
     */
    public function nextPause(int $tried, float $waited, ?float $asked, bool $watched): ?float
    {
        if ($tried >= $this->times) {
            return null;
        }

        $pause = max($this->seconds * 2 ** $tried, $asked ?? 0.0);

        return $waited + $pause > ($this->longest ?? ($watched ? self::WATCHED : self::UNWATCHED)) ? null : $pause;
    }
}
