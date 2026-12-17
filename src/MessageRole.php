<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Qui parle dans un message d'une conversation : la personne, l'assistant, ou un outil qui
 * répond à l'assistant.
 */
enum MessageRole: string
{
    case User = 'user';
    case Assistant = 'assistant';
    case Tool = 'tool';
}
