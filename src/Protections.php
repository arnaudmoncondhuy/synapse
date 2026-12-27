<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Si une protection est active : celles du paquet ({@see Protection}), et celles que l'application
 * déclare sous `synapse.protections`. Elles se règlent au même endroit, pour toute l'application.
 *
 * Une protection que les réglages ne nomment pas est active, comme toutes sans réglages ou quand
 * ils ne peuvent pas se lire.
 */
final readonly class Protections
{
    /**
     * @param array<string, array{label: string, description: string, guards?: ?string, risk?: ?string}> $own celles de l'application, par leur nom
     */
    public function __construct(
        private SettingsStore $settings,
        private array $own = [],
    ) {
    }

    /**
     * @param Protection|string $protection une protection du paquet, ou le nom d'une protection de l'application
     *
     * @throws \InvalidArgumentException quand personne ne déclare ce nom
     */
    public function active(Protection|string $protection): bool
    {
        $name = $protection instanceof Protection ? $protection->value : $protection;

        if (null === Protection::tryFrom($name) && !isset($this->own[$name])) {
            throw new \InvalidArgumentException(\sprintf('Aucune protection ne s\'appelle « %s » : la déclarer sous synapse.protections.', $name));
        }

        try {
            return $this->settings->current()?->settings()->protectionOn($name) ?? true;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Celles que les réglages coupent, par leur nom, en mots : « « Aucun moyen de contact » (contacts) ».
     *
     * @return array<string, string>
     */
    public function off(): array
    {
        $off = array_filter($this->all(), static fn (array $protection): bool => !$protection['active']);

        return array_combine(array_keys($off), array_map(static fn (string $name, array $protection): string => \sprintf('« %s » (%s)', $protection['label'], $name), array_keys($off), $off));
    }

    /**
     * Toutes les protections, par leur nom : celles du paquet, puis celles de l'application. `guards`
     * et `risk` disent en une phrase ce que chacune fait, et ce que l'on risque à la couper ; celle de
     * l'application qui ne les donne pas a la première phrase de sa description, et pas de risque.
     *
     * @return array<string, array{label: string, description: string, guards: string, risk: ?string, active: bool}>
     */
    public function all(): array
    {
        $all = [];

        foreach (Protection::cases() as $protection) {
            $all[$protection->value] = ['label' => $protection->label(), 'description' => $protection->description(), 'guards' => $protection->guards(), 'risk' => $protection->risk(), 'active' => $this->active($protection)];
        }

        foreach ($this->own as $name => $own) {
            $all[$name] ??= ['label' => $own['label'], 'description' => $own['description'], 'guards' => $own['guards'] ?? preg_split('/(?<=[.!?])\s/u', trim($own['description']), 2)[0] ?? $own['description'], 'risk' => $own['risk'] ?? null, 'active' => $this->active($name)];
        }

        return $all;
    }
}
