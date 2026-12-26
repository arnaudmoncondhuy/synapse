<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

/**
 * Où la porte apprend, pendant qu'un appel attend, que la personne a demandé l'arrêt de la réponse :
 * qui fait la réponse d'un fil y dit comment le savoir, le temps de la faire.
 *
 * @internal
 */
final class StopRequests
{
    /** @var array<string, \Closure(): bool> */
    private array $watched = [];

    /**
     * @param \Closure(): bool $asked si l'arrêt est demandé, au moment où on l'appelle
     */
    public function watch(string $conversation, \Closure $asked): void
    {
        $this->watched[$conversation] = $asked;
    }

    public function forget(string $conversation): void
    {
        unset($this->watched[$conversation]);
    }

    public function watches(?string $conversation): bool
    {
        return isset($this->watched[$conversation ?? '']);
    }

    /**
     * Faux aussi quand la question n'a pas pu être posée : l'appel continue.
     */
    public function asked(?string $conversation): bool
    {
        try {
            return isset($this->watched[$conversation ?? '']) && ($this->watched[$conversation ?? ''])();
        } catch (\Throwable) {
            return false;
        }
    }
}
