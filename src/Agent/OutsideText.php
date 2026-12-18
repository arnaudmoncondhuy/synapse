<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\SecretMask;

/**
 * Ce qu'un outil répond quand il rapporte un texte qu'il n'a pas écrit — un mail, une page, une
 * note saisie par quelqu'un d'autre. L'assistant et le serveur MCP le rendent au modèle dans un
 * cadre neuf ({@see Fence}), derrière la phrase qui l'introduit, et sans ses secrets, ses
 * courriels ni ses numéros de téléphone ({@see SecretMask}), sauf quand l'outil dit en avoir
 * besoin.
 */
final readonly class OutsideText
{
    /**
     * @param string $intro    ce que l'outil dit du texte, par exemple « Voici le mail d'Anne. »
     * @param bool   $contacts vrai quand le modèle a besoin des courriels et des téléphones du texte
     */
    public function __construct(
        public string $text,
        public string $intro = '',
        public bool $contacts = false,
    ) {
    }

    public function told(?Fence $fence = null): string
    {
        $fence ??= Fence::draw();

        $text = SecretMask::hide($this->text);

        return ltrim($this->intro."\n".$fence->rule()."\n\n".$fence->wrap($this->contacts ? $text : SecretMask::hideContacts($text)));
    }
}
