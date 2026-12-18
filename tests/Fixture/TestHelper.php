<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Helper;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * Un aide d'essai, qui lit les fiches sous l'usage de recherche.
 */
final readonly class TestHelper implements Helper
{
    /**
     * @param list<string> $tools
     */
    public function __construct(
        private string $name = 'lecteur',
        private array $tools = ['look_up', 'delegate'],
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return 'Lit une fiche et en dit l\'essentiel.';
    }

    public function purpose(): Purpose
    {
        return TestPurpose::Research;
    }

    public function instructions(): string
    {
        return 'Tu lis les fiches avec soin.';
    }

    public function tools(): array
    {
        return $this->tools;
    }
}
