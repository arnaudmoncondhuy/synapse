<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

/**
 * Un outil que l'assistant a appelé pour une réponse, tel que le bilan sous la réponse le montre.
 */
final readonly class TraceLine
{
    public const string DONE = 'done';

    public const string FAILED = 'failed';

    public const string REFUSED = 'refused';

    /**
     * @param string         $label  ce que l'outil déclare faire, en toutes lettres
     * @param string         $state  {@see DONE}, {@see FAILED} ou {@see REFUSED}
     * @param string|null    $code   pour un calcul, le programme exécuté
     * @param string|null    $result pour un calcul, ce qu'il a rendu
     * @param ShownPage|null $page   pour la lecture d'une page web, ce qui a été fait et vu
     */
    public function __construct(
        public string $label,
        public string $state,
        public ?string $code = null,
        public ?string $result = null,
        public ?ShownPage $page = null,
    ) {
    }
}
