<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le chemin d'un rôle jusqu'au modèle qui le tient : quel modèle, par quelle plateforme, depuis
 * quelle zone, à quel tarif, avec quel niveau de réflexion.
 */
final readonly class ModelRoute
{
    /**
     * @param non-empty-string $model    le nom du modèle, tel que la plateforme le connaît
     * @param string           $platform l'identifiant du service de la plateforme qui le sert
     */
    public function __construct(
        public string $model,
        public string $platform,
        public Family $family,
        public ?string $region,
        public Tariff $tariff,
        public ?Thinking $thinking,
    ) {
    }
}
