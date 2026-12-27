<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une option de l'IA qui peut se couper. L'admin lui donne l'un des trois réglages de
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

    /** Après une réponse lue à voix haute, le micro se rouvre pour attendre la suite. */
    case VoiceConversation = 'voice_conversation';

    /** L'assistant relit les notes retenues, et propose d'en retenir de nouvelles. */
    case Memory = 'memory';

    /** Le modèle peut écrire un programme Python et le faire exécuter dans le bac à sable. */
    case RunCode = 'run_code';

    /** Le modèle peut faire lire une vraie page web, ouverte dans le navigateur du serveur. */
    case BrowseWeb = 'browse_web';

    /** L'assistant regarde de lui-même aux moments prévus, et écrit quand quelque chose mérite d'être dit. */
    case Wakes = 'wakes';

    public function label(): string
    {
        return match ($this) {
            self::WebSearch => 'Recherche sur internet',
            self::Openings => 'Pistes pour commencer',
            self::Voice => 'La voix',
            self::VoiceConversation => 'La conversation vocale',
            self::Memory => 'La mémoire',
            self::RunCode => 'Les calculs en Python',
            self::BrowseWeb => 'La lecture de pages web',
            self::Wakes => 'Les initiatives de l\'assistant',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::WebSearch => 'L\'assistant peut chercher sur internet pour répondre, là où l\'application le lui permet.',
            self::Openings => 'Une discussion pas encore commencée propose quelques questions à poser.',
            self::Voice => 'Dicter son message au micro, et entendre une phrase de la réponse, lue à voix haute.',
            self::VoiceConversation => 'Après une réponse lue à voix haute, le micro se rouvre tout seul pour attendre votre suite, jusqu\'à un silence.',
            self::Memory => 'L\'assistant relit ce qui a été retenu, et propose de retenir ce qui servira encore ; rien ne se retient sans votre accord.',
            self::RunCode => 'L\'assistant peut écrire un petit programme et le faire exécuter, dans un espace fermé, pour résumer un tableau, dessiner un graphique ou mener un long calcul.',
            self::BrowseWeb => 'L\'assistant peut faire ouvrir une vraie page d\'internet pour y vérifier un horaire, un prix ou une disponibilité ; la page est lue, rien ne s\'y achète ni ne s\'y réserve.',
            self::Wakes => 'L\'assistant regarde de lui-même, aux moments prévus, et vous écrit quand quelque chose mérite d\'être dit ; il ne fait alors que lire.',
        };
    }

    /**
     * Ce que l'option demande au modèle, quand elle passe par lui.
     */
    public function capability(): ?Capability
    {
        return match ($this) {
            self::WebSearch => Capability::WebSearch,
            self::Voice => Capability::SpeechOutput,
            self::Openings, self::VoiceConversation, self::Memory, self::RunCode, self::BrowseWeb, self::Wakes => null,
        };
    }
}
