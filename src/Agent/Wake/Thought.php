<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Wake;

/**
 * Ce que la réflexion d'un réveil a rendu : sa décision, telle que le modèle l'a écrite, ce que
 * les mains prêtées ont fait, et de quoi décider une seconde fois quand son mot est retenu,
 * par l'application ou parce qu'il porte un contact.
 *
 * @internal
 */
final readonly class Thought
{
    /**
     * @param array<mixed>|null                    $decision ce que « decide » a reçu ; nul quand la réflexion n'a pas décidé
     * @param list<string>                         $made     une phrase par geste fait
     * @param (\Closure(string): (self|null))|null $again    rend au modèle la raison pour laquelle son mot n'est pas parti, et rend sa seconde décision, ou nul quand les plafonds ne laissent pas partir cet appel ; nul quand la réflexion ne décide plus
     */
    public function __construct(
        public ?array $decision,
        public array $made,
        public ?\Closure $again = null,
    ) {
    }
}
