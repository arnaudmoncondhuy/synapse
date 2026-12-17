<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Http;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Ce qui bat pendant qu'on attend le modèle.
 *
 * Le modèle reste parfois une minute sans rien rendre : il réfléchit, cherche sur le web, ne
 * répond qu'une fois sa réponse prête. Pendant ce silence, le client HTTP qui lui parle relève
 * l'avancement de l'échange à peu près chaque seconde ({@see PulsingHttpClient}), et chaque relevé
 * est un battement. La réponse en direct s'y accroche pour envoyer au navigateur, toutes les
 * {@see self::EVERY} secondes au plus, un signe de vie qui garde la connexion ouverte.
 *
 * Hors d'une réponse en direct, personne n'écoute, et un battement ne fait rien.
 */
final class Pulse implements ResetInterface
{
    /** L'écart entre deux signes de vie, en secondes. */
    public const int EVERY = 10;

    /** @var (\Closure(): void)|null */
    private ?\Closure $listener = null;

    private float $last = 0.0;

    public function __construct(
        private readonly int $every = self::EVERY,
    ) {
    }

    /**
     * @param \Closure(): void $listener appelé pour chaque signe de vie à envoyer
     */
    public function watch(\Closure $listener): void
    {
        $this->listener = $listener;
        $this->last = microtime(true);
    }

    /**
     * Referme l'écoute : l'attente d'une réponse suivante ne battrait pas dans le flux de la
     * précédente, déjà fermé.
     */
    public function forget(): void
    {
        $this->listener = null;
    }

    public function beat(): void
    {
        if (null === $this->listener) {
            return;
        }

        $now = microtime(true);

        if ($now - $this->last < $this->every) {
            return;
        }

        $this->last = $now;
        ($this->listener)();
    }

    public function reset(): void
    {
        $this->listener = null;
    }
}
