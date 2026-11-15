<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

/**
 * Les gestes d'un agent qui attendent la décision d'une personne.
 */
enum ApprovalScope: string
{
    /** L'agent agit seul. */
    case Nothing = 'nothing';

    /** Ce qui ne se rattrape pas attend une décision ; le reste se fait seul. */
    case Destructive = 'destructive';

    /** Toute écriture attend une décision. */
    case Writes = 'writes';
}
