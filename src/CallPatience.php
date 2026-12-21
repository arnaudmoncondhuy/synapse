<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Combien de secondes l'appel en cours peut attendre son fournisseur, quand il ne doit pas attendre
 * autant que les autres : une voix qui arrive après le texte qu'elle lit ne sert plus.
 *
 * Le client HTTP d'une plateforme qui la lit ({@see Bridge\Google\GoogleTokenHttpClient}) borne
 * chaque requête partie pendant {@see self::during()} ; hors de là, ses délais restent les siens.
 */
final class CallPatience
{
    private ?float $seconds = null;

    /**
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    public function during(float $seconds, \Closure $call): mixed
    {
        if ($seconds <= 0) {
            throw new \InvalidArgumentException('Une patience se compte en secondes, plus de zéro.');
        }

        $before = $this->seconds;
        $this->seconds = null === $before ? $seconds : min($before, $seconds);

        try {
            return $call();
        } finally {
            $this->seconds = $before;
        }
    }

    /**
     * Les secondes permises à la requête qui part maintenant, ou nul quand rien ne la presse.
     */
    public function seconds(): ?float
    {
        return $this->seconds;
    }
}
