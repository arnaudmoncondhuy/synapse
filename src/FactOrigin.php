<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Qui a fixé un fait : la personne (qui l'a écrit, accepté ou corrigé), ou l'assistant en
 * déduisant. L'assistant ne revoit librement que ce qu'il a fixé lui-même.
 */
enum FactOrigin: string
{
    case Person = 'human';
    case Assistant = 'ai';
}
