<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

/**
 * Une allure telle que la fenêtre la propose : son nom, si c'est celle du fil, et si le modèle
 * qui la sert garde les données en Europe.
 */
final readonly class PaceChoice
{
    public function __construct(
        public string $key,
        public string $label,
        public bool $chosen,
        public bool $europe,
    ) {
    }
}
