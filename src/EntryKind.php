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
