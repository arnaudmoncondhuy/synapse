<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Wake;

/**
 * Un réveil d'essai : une fois par heure pour chaque compte, il regarde le texte qu'on lui donne
 * et garde ce qu'il remet.
 */
final class TestWake implements Wake
{
    /** @var array<string, string> */
    public array $delivered = [];

    /**
     * @param list<string>           $accounts
     * @param array<string, ?string> $briefs   ce qu'il regarde, par compte ; absent, « Le dossier 14. »
     * @param list<string>           $refusing les comptes à qui rien ne peut être remis
     */
    public function __construct(
        private readonly array $accounts = ['anne', 'bruno'],
        private readonly array $briefs = [],
        private readonly array $refusing = [],
    ) {
    }

    public function name(): string
    {
        return 'essai';
    }

    public function purpose(): Purpose
    {
        return TestPurpose::Chat;
    }

    public function accounts(): iterable
    {
        return $this->accounts;
    }

    public function due(string $account, \DateTimeImmutable $now, ?\DateTimeImmutable $last): bool
    {
        return null === $last || $last <= $now->modify('-1 hour');
    }

    public function instructions(): string
    {
        return 'Tu suis les dossiers de la personne.';
    }

    public function brief(string $account, \DateTimeImmutable $now): ?string
    {
        return \array_key_exists($account, $this->briefs) ? $this->briefs[$account] : 'Le dossier 14.';
    }

    public function deliver(string $account, string $text, Initiative $initiative): void
    {
        if (\in_array($account, $this->refusing, true)) {
            throw new \RuntimeException('Le téléphone ne répond pas.');
        }

        $this->delivered[$account] = $text;
    }
}
