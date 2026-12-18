<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Fence;

/**
 * Ce qu'un outil répond quand il rapporte un texte qu'il n'a pas écrit — un mail, une page, une
 * note saisie par quelqu'un d'autre. L'assistant et le serveur MCP le rendent au modèle dans un
 * cadre neuf ({@see Fence}), derrière la phrase qui l'introduit.
 */
final readonly class OutsideText
{
    /**
     * @param string $intro ce que l'outil dit du texte, par exemple « Voici le mail d'Anne. »
     */
    public function __construct(
        public string $text,
        public string $intro = '',
    ) {
    }

    public function told(?Fence $fence = null): string
    {
        $fence ??= Fence::draw();

        return ltrim($this->intro."\n".$fence->rule()."\n\n".$fence->wrap($this->text));
    }
}
