<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Ce que l'assistant est en train de faire, à montrer à la personne pendant qu'elle attend.
 */
final readonly class Step
{
    public const string THINKING = 'Je réfléchis';

    public const string TOOL = 'Je cherche ce qu\'il me faut';

    public const string GESTURE = 'Je fais ce que vous avez accepté';

    /**
     * @param string|null $tool l'outil au travail, nul quand c'est le modèle
     */
    public function __construct(
        public string $label,
        public ?string $tool = null,
    ) {
    }
}
