<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un étage d'une tâche : une étape qui appelle le modèle de son propre préréglage, et parfois avec
 * sa propre réflexion. La discussion qui répond d'abord vite, puis passe la main au préréglage
 * courant qui a les outils, a deux étages.
 *
 * L'application déclare les étages d'un usage par {@see StagedPurpose} ; les réglages peuvent
 * changer le préréglage, le modèle et la réflexion de chacun (`purposes.<usage>.stages.<étage>`), et
 * un appel nomme le sien par `CallContext::$stage`.
 */
final readonly class Stage
{
    public const int NAME_LENGTH = 64;

    /**
     * @param string        $name     son nom stable, celui des réglages et du journal : des minuscules, des chiffres, « - », « _ » ou « . »
     * @param Role|null     $role     le préréglage de départ dont le modèle le sert ; nul : le modèle de la tâche, celui de son préréglage ou le sien
     * @param Thinking|null $thinking sa réflexion ; nulle : celle du modèle qui le sert
     * @param string|null   $label    son nom lisible : « Répondre vite », « Avec les outils »
     * @param string|null   $preset   le préréglage de l'application qui le sert, déclaré sous `presets` ; il passe avant `$role`, qui sert quand les réglages ne le déclarent pas
     */
    public function __construct(
        public string $name,
        public ?Role $role = null,
        public ?Thinking $thinking = null,
        public ?string $label = null,
        public ?string $preset = null,
    ) {
        if (1 !== preg_match('/^[a-z0-9][a-z0-9_.-]*$/', $name) || \strlen($name) > self::NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Le nom d\'un étage, « %s », s\'écrit en minuscules, chiffres, « - », « _ » ou « . », en %d caractères au plus.', $name, self::NAME_LENGTH));
        }
    }

    /**
     * Les étages que l'application déclare pour cet usage ; aucun quand il n'en déclare pas.
     *
     * @return list<self>
     */
    public static function of(Purpose $purpose): array
    {
        return $purpose instanceof StagedPurpose ? $purpose->stages() : [];
    }

    /**
     * L'étage de cet usage qui porte ce nom.
     *
     * @throws \InvalidArgumentException quand l'usage ne le déclare pas
     */
    public static function named(Purpose $purpose, string $name): self
    {
        foreach (self::of($purpose) as $stage) {
            if ($stage->name === $name) {
                return $stage;
            }
        }

        throw new \InvalidArgumentException(\sprintf('La tâche « %s » ne déclare pas d\'étage « %s ».', $purpose->value, $name));
    }

    /**
     * Son nom lisible : le sien, sinon son nom stable.
     */
    public function title(): string
    {
        return null === $this->label || '' === trim($this->label) ? $this->name : trim($this->label);
    }
}
