<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui vient de se passer dans un travail qu'on suit.
 */
enum ProgressKind: string
{
    /** Un morceau de la réponse du modèle vient d'arriver. */
    case Text = 'text';

    /** Un outil part. */
    case ToolStarted = 'tool_started';

    /** Un outil a rendu son résultat. */
    case ToolFinished = 'tool_finished';

    /** Un outil a échoué, ou a été interrompu. */
    case ToolFailed = 'tool_failed';

    /** Le début du fil vient d'être résumé, parce qu'il devenait trop long. */
    case Summarized = 'summarized';

    /** Un outil attend la décision d'une personne : le travail s'arrête là. */
    case ApprovalRequested = 'approval_requested';
}
