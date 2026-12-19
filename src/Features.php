<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Si une fonction sert, pour une personne : le réglage de l'admin, puis, quand il laisse le choix,
 * l'interrupteur de la personne.
 *
 * Une fonction que les réglages ne nomment pas est toujours activée ; une personne qui n'a pas
 * encore choisi la garde, et un appel fait au nom de personne aussi.
 */
final readonly class Features
{
    /**
     * @param list<Feature>|null $offered les fonctions que l'application offre ; nul, toutes
     */
    public function __construct(
        private SettingsStore $settings,
        private FeatureChoices $choices,
        private ?array $offered = null,
    ) {
    }

    /**
     * Les fonctions que l'application offre : seules elles se règlent à l'écran.
     *
     * @return list<Feature>
     */
    public function offered(): array
    {
        return $this->offered ?? Feature::cases();
    }

    public function modeOf(Feature $feature): FeatureMode
    {
        return $this->settings->current()?->settings()->featureMode($feature) ?? FeatureMode::On;
    }

    public function enabled(Feature $feature, ?string $account): bool
    {
        return match ($this->modeOf($feature)) {
            FeatureMode::Off => false,
            FeatureMode::On => true,
            FeatureMode::Choice => null === $account || ($this->choices->choiceOf($account, $feature) ?? true),
        };
    }

    /**
     * Si l'action n'est pas coupée par l'admin ; une action que les réglages ne nomment pas est proposée.
     */
    public function toolOn(string $name): bool
    {
        return $this->settings->current()?->settings()->toolOn($name) ?? true;
    }

    /**
     * Les fonctions laissées au choix des personnes, avec ce que celle-ci a choisi.
     *
     * @return list<array{feature: Feature, enabled: bool}>
     */
    public function choosable(string $account): array
    {
        $choosable = [];

        foreach ($this->offered() as $feature) {
            if (FeatureMode::Choice === $this->modeOf($feature)) {
                $choosable[] = ['feature' => $feature, 'enabled' => $this->choices->choiceOf($account, $feature) ?? true];
            }
        }

        return $choosable;
    }

    /**
     * Ce qu'un appel peut demander au modèle, une fois retirées les fonctions coupées pour la
     * personne au nom de qui il part.
     *
     * @param list<Capability> $capabilities
     *
     * @return list<Capability>
     */
    public function allowed(array $capabilities, ?string $account): array
    {
        foreach (Feature::cases() as $feature) {
            $capability = $feature->capability();

            if (null !== $capability && \in_array($capability, $capabilities, true) && !$this->enabled($feature, $account)) {
                $capabilities = array_values(array_filter($capabilities, static fn (Capability $asked): bool => $asked !== $capability));
            }
        }

        return $capabilities;
    }
}
