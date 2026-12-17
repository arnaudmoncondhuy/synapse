<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Des réglages qui laisseraient un appel partir sans modèle, sans prix ou sans taux : ils ne
 * s'enregistrent pas. Toutes les fautes sont nommées d'un coup.
 */
final class SettingsRejected extends \InvalidArgumentException
{
    /**
     * @param list<string> $faults
     */
    private function __construct(
        public readonly array $faults,
    ) {
        parent::__construct("Ces réglages ne s'enregistrent pas :\n  - ".implode("\n  - ", $faults));
    }

    /**
     * @param list<string> $faults
     */
    public static function of(array $faults): self
    {
        return new self($faults);
    }
}
