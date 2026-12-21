<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Qui a fixé la valeur d'un champ : la personne elle-même, l'assistant (une réponse, un réveil, un
 * travail de fond), ou un service relié qui agit à la demande de la personne (le serveur MCP).
 */
enum SetBy: string
{
    case Person = 'human';

    case Assistant = 'ai';

    case Connector = 'connector';
}
