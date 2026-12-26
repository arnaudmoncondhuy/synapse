<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;

/**
 * Les réglages de l'application, avec de quoi jouer un essai que les plafonds n'arrêtent pas.
 *
 * Pendant {@see withoutCeilings()}, et dans ce seul processus, les réglages lus n'ont plus les
 * plafonds que la porte vérifie avant un appel : le jour, la réserve, les usages, les personnes et
 * les appels d'une heure. Le reste ne change pas (modèles, réflexion, prix, plafond d'une réponse,
 * gestes comptés), et chaque appel s'écrit au journal avec son coût. Hors des environnements `dev` et
 * `test`, l'essai se joue avec tous les plafonds.
 *
 * Le paquet n'en déclare aucun service : l'application qui fait des essais en décore son
 * {@see SettingsStore}.
 */
final class TrialSettings implements SettingsStore
{
    private const array LIFTED = ['daily' => null, 'reserve' => null, 'accounts' => null, 'person_hourly' => null];

    private const array ENVIRONMENTS = ['dev', 'test'];

    private bool $lifted = false;

    /**
     * @param string $environment l'environnement de l'application (`%kernel.environment%`)
     */
    public function __construct(
        private readonly SettingsStore $inner,
        private readonly string $environment,
    ) {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $trial
     *
     * @return T
     */
    public function withoutCeilings(\Closure $trial): mixed
    {
        $before = $this->lifted;
        $this->lifted = \in_array($this->environment, self::ENVIRONMENTS, true);

        try {
            return $trial();
        } finally {
            $this->lifted = $before;
        }
    }

    public function current(): ?SettingsVersion
    {
        $version = $this->inner->current();

        if (!$this->lifted || null === $version) {
            return $version;
        }

        $ceilings = \is_array($version->document['ceilings'] ?? null) ? $version->document['ceilings'] : [];
        $ceilings = ['daily' => null, 'purposes' => []] + array_diff_key($ceilings, self::LIFTED);

        return new SettingsVersion($version->id, $version->savedAt, $version->author, $version->note, ['ceilings' => $ceilings] + $version->document);
    }

    /**
     * @throws \LogicException pendant un essai : les réglages lus n'ont pas leurs plafonds, et les
     *                         enregistrer les effacerait
     */
    public function add(SettingsVersion $version): void
    {
        if ($this->lifted) {
            throw new \LogicException('Aucun réglage ne s\'enregistre pendant un essai sans plafonds.');
        }

        $this->inner->add($version);
    }

    public function history(int $limit = 50): array
    {
        return $this->inner->history($limit);
    }
}
