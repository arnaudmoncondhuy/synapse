<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où en est un serveur MCP qu'une personne a ajouté.
 */
enum AddedServerState: string
{
    /** Ajouté, pas encore connecté : aucun de ses outils n'est offert. */
    case Waiting = 'waiting';

    /** Connecté : ses outils s'offrent à l'assistant, pour cette personne. */
    case Connected = 'connected';

    /** Le serveur ne reconnaît plus la connexion : la personne doit la refaire. */
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'À connecter',
            self::Connected => 'Connecté',
            self::Expired => 'À reconnecter',
        };
    }
}
