<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Comment s'est fini un passage d'un réveil.
 */
enum InitiativeOutcome: string
{
    /** L'assistant a écrit à la personne. */
    case Spoke = 'spoke';

    /** Il lui a posé une question. */
    case Asked = 'asked';

    /** Il a gardé un mot, qui sonnera plus tard. */
    case Kept = 'kept';

    /** Il a regardé, et rien ne méritait d'être dit. */
    case Silent = 'silent';

    /** Il voulait parler, mais une borne ou l'application l'a retenu. */
    case Held = 'held';

    /** La situation n'a pas changé depuis son dernier regard : aucun appel n'est parti. */
    case Unchanged = 'unchanged';

    /** Il n'y avait rien à regarder : aucun appel n'est parti. */
    case Nothing = 'nothing';

    /** Un plafond a arrêté le passage avant qu'il ne réponde. */
    case Braked = 'braked';

    /** Le passage a échoué. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Spoke => 'A écrit',
            self::Asked => 'A posé une question',
            self::Kept => 'A gardé un mot',
            self::Silent => 'S\'est tu',
            self::Held => 'Retenu',
            self::Unchanged => 'Rien de neuf',
            self::Nothing => 'Rien à regarder',
            self::Braked => 'Arrêté par une limite de dépense',
            self::Failed => 'Échec',
        };
    }
}
