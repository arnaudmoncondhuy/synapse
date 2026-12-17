<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Pourquoi un fournisseur n'a pas servi un appel, quand la cause est de son côté ou de celui des
 * réglages, et non dans ce que l'appel demandait.
 *
 * Sa valeur s'écrit au journal à la place du nom de l'erreur : un nom court, sans rien de ce que
 * le fournisseur a répondu.
 */
enum ProviderFailure: string
{
    /** Le modèle n'existe pas sous ce nom, ou pas dans cette région, ou plus du tout. */
    case NotFound = 'not_found';

    /** Le quota est atteint, ou le fournisseur limite le débit. */
    case RateLimited = 'rate_limited';

    /** Le fournisseur est en panne ou saturé. */
    case Unavailable = 'unavailable';

    /** La connexion n'a pas abouti : délai dépassé, réseau coupé. */
    case Unreachable = 'unreachable';

    /** Le fournisseur refuse l'accès : clé, compte de service ou droits du projet. */
    case Denied = 'denied';

    /**
     * Si le modèle suivant du rôle peut être essayé. Un accès refusé ne s'y prête pas : c'est un
     * réglage à corriger, qu'un autre modèle cacherait.
     */
    public function triesNext(): bool
    {
        return self::Denied !== $this;
    }

    public function describe(): string
    {
        return match ($this) {
            self::NotFound => 'le fournisseur ne connaît pas ce modèle dans cette région',
            self::RateLimited => 'le quota du fournisseur est atteint',
            self::Unavailable => 'le fournisseur est en panne ou saturé',
            self::Unreachable => 'le fournisseur n\'a pas pu être joint',
            self::Denied => 'le fournisseur refuse l\'accès (clé, compte de service ou droits du projet)',
        };
    }
}
