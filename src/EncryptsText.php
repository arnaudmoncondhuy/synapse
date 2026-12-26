<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Des {@see Conversations} qui peuvent garder leur texte chiffré : la recherche par les mots y est
 * alors fermée ({@see SearchClosed}).
 *
 * Facultatif : des conversations gardées autrement, sans cette interface, se cherchent par leurs
 * mots.
 */
interface EncryptsText
{
    /**
     * Si le texte des conversations se range chiffré.
     */
    public function encryptsText(): bool;
}
