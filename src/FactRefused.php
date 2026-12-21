<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un fait, ou une preuve, qui ne peut pas se retenir tel quel ; le message dit pourquoi, à qui
 * l'a proposé.
 */
final class FactRefused extends \DomainException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
