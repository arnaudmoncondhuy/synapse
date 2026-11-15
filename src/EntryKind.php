<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La sorte d'une ligne du fil.
 */
enum EntryKind: string
{
    /** Ce que la personne, ou l'événement, demande. */
    case UserMessage = 'user_message';

    /** Ce que le modèle répond : du texte, des appels d'outils, ou les deux. */
    case AssistantMessage = 'assistant_message';

    /** Un outil va s'exécuter. Écrit avant, pour savoir après une coupure qu'il était parti. */
    case ToolStarted = 'tool_started';

    /** Ce qu'un outil a rendu, ou pourquoi il n'a rien rendu. */
    case ToolResult = 'tool_result';

    /** Un geste attend la décision d'une personne. Le modèle ne lit pas cette ligne. */
    case ApprovalRequested = 'approval_requested';

    /** La décision rendue : accordé, refusé, ou jamais répondu. Le modèle ne lit pas cette ligne. */
    case ApprovalDecided = 'approval_decided';

    /**
     * Le résumé du début du fil, écrit quand il devient trop long. Le modèle le lit à la place des
     * lignes qu'il couvre, qui restent dans le fil.
     */
    case Summary = 'summary';

    /** Une note du moteur : un plafond atteint, une erreur. Le modèle ne la lit pas. */
    case Note = 'note';

    /**
     * Vrai pour les lignes que le modèle relit.
     */
    public function isMessage(): bool
    {
        return self::UserMessage === $this || self::AssistantMessage === $this || self::ToolResult === $this;
    }
}
