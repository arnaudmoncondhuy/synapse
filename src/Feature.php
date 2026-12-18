<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une fonction de l'IA qui peut se couper. L'admin lui donne l'un des trois réglages de
 * {@see FeatureMode} ; au choix de la personne, chacune a son propre interrupteur.
 */
enum Feature: string
{
    /** Le modèle peut chercher sur internet pour répondre. */
    case WebSearch = 'web_search';

    /** Une discussion pas encore commencée propose des pistes. */
    case Openings = 'openings';

    public function label(): string
    {
        return match ($this) {
            self::WebSearch => 'Recherche sur internet',
            self::Openings => 'Pistes pour commencer',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::WebSearch => 'L\'assistant peut chercher sur internet pour répondre, là où l\'application le lui permet.',
            self::Openings => 'Une discussion pas encore commencée propose quelques questions à poser.',
        };
    }

    /**
     * Ce que la fonction demande au modèle, quand elle passe par lui.
     */
    public function capability(): ?Capability
    {
        return match ($this) {
            self::WebSearch => Capability::WebSearch,
            self::Openings => null,
        };
    }
}
