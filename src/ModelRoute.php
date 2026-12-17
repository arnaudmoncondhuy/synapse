<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le chemin d'un rôle jusqu'à un modèle qui le tient : quel modèle, par quelle plateforme, depuis
 * quelle région, à quel tarif, avec quel niveau de réflexion, et jusqu'à quand.
 */
final readonly class ModelRoute
{
    /**
     * @param non-empty-string    $model    le nom du modèle, tel que la plateforme le connaît
     * @param string              $platform l'identifiant du service de la plateforme qui le sert
     * @param string              $name     le nom du modèle dans les réglages
     * @param ?\DateTimeImmutable $retires  le jour où le fournisseur le retire, s'il est annoncé
     */
    public function __construct(
        public string $model,
        public string $platform,
        public Family $family,
        public ?string $region,
        public Tariff $tariff,
        public ?Thinking $thinking,
        public string $name = '',
        public ?\DateTimeImmutable $retires = null,
    ) {
    }

    /**
     * Le même chemin, avec un autre niveau de réflexion.
     */
    public function thinking(Thinking $level): self
    {
        return new self($this->model, $this->platform, $this->family, $this->region, $this->tariff, $level, $this->name, $this->retires);
    }

    public function isRetiredAt(\DateTimeImmutable $day): bool
    {
        return null !== $this->retires && $day >= $this->retires;
    }
}
