<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une consigne refusée : aucune version n'est enregistrée.
 */
final class PromptRejected extends \RuntimeException
{
    /**
     * @param list<string> $faults
     */
    private function __construct(string $message, public readonly array $faults)
    {
        parent::__construct($message);
    }

    /**
     * @param list<string> $faults
     */
    public static function of(array $faults): self
    {
        return new self('La consigne est refusée : '.implode(' ', $faults), $faults);
    }
}
