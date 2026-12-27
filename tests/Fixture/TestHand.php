<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\HandResult;
use ArnaudMoncondhuy\Synapse\WakeHand;

/**
 * Une main d'essai, prêtée à la réflexion d'un réveil : elle note ce qu'on lui demande, et garde
 * chaque appel.
 */
final class TestHand implements WakeHand
{
    /** @var list<array{account: string, arguments: array<string, mixed>}> */
    public array $calls = [];

    public function __construct(private readonly string $name = 'write_note')
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return 'Écrit une note pour la personne.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => ['text' => ['type' => 'string', 'description' => 'Le texte de la note.']], 'required' => ['text'], 'additionalProperties' => false];
    }

    public function instructions(): string
    {
        return 'Tu peux écrire une note avec « write_note ».';
    }

    public function triage(): string
    {
        return 'Une note à écrire vaut aussi la peine.';
    }

    /**
     * Combien de gestes elle a faits.
     */
    public function made(): int
    {
        return \count($this->calls);
    }

    public function call(string $account, array $arguments, \DateTimeImmutable $now): HandResult
    {
        $this->calls[] = ['account' => $account, 'arguments' => $arguments];
        $text = \is_string($arguments['text'] ?? null) ? $arguments['text'] : '';

        return new HandResult('C\'est noté.', 'J\'ai noté « '.$text.' ».');
    }
}
