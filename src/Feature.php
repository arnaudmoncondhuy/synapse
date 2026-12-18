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

    /** La personne dicte son message, et entend la réponse. */
    case Voice = 'voice';

    /** L'assistant relit les notes retenues, et propose d'en retenir de nouvelles. */
    case Memory = 'memory';

    public function label(): string
    {
        return match ($this) {
            self::WebSearch => 'Recherche sur internet',
            self::Openings => 'Pistes pour commencer',
            self::Voice => 'La voix',
            self::Memory => 'La mémoire',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::WebSearch => 'L\'assistant peut chercher sur internet pour répondre, là où l\'application le lui permet.',
            self::Openings => 'Une discussion pas encore commencée propose quelques questions à poser.',
            self::Voice => 'Dicter son message au micro, et entendre une phrase de la réponse, lue à voix haute.',
            self::Memory => 'L\'assistant relit ce qui a été retenu, et propose de retenir ce qui servira encore ; rien ne se retient sans votre accord.',
        };
    }

    /**
     * Ce que la fonction demande au modèle, quand elle passe par lui.
     */
    public function capability(): ?Capability
    {
        return match ($this) {
            self::WebSearch => Capability::WebSearch,
            self::Voice => Capability::SpeechOutput,
            self::Openings, self::Memory => null,
        };
    }
}
