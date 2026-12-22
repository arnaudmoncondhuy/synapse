<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le modèle a répondu et la réponse se paie, mais elle s'est arrêtée avant sa fin : la forme
 * imposée n'a pas été tenue, ou ce qui en est arrivé est coupé. Rien n'en est rendu, ni texte, ni
 * objet, ni appel d'outil.
 */
final class UnfinishedAnswer extends \RuntimeException
{
    /** La fin que Claude donne à une réponse qui n'a pas pu suivre la forme imposée. */
    public const string FORMAT_NOT_HELD = 'schema_enforcement_failed';

    /**
     * @param string $stopReason la fin que le fournisseur a donnée, dans ses mots
     */
    public function __construct(
        public readonly string $model,
        public readonly string $stopReason,
    ) {
        parent::__construct(\sprintf('Le modèle « %s » n\'a pas fini sa réponse (%s) : rien n\'en est gardé.', $model, match ($stopReason) {
            self::FORMAT_NOT_HELD => 'il n\'a pas tenu la forme imposée',
            'max_tokens' => 'le plafond d\'écriture est atteint',
            'model_context_window_exceeded' => 'la fenêtre du modèle est pleine',
            'refusal' => 'il a refusé de répondre',
            default => $stopReason,
        }));
    }

    /**
     * Si la même demande peut réussir une autre fois : une forme manquée, oui ; un plafond atteint
     * ou un refus se répéterait.
     */
    public function mayPassAgain(): bool
    {
        return self::FORMAT_NOT_HELD === $this->stopReason;
    }
}
