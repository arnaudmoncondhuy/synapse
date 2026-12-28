<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une version d'une consigne : son texte, qui l'a enregistré, quand, et pourquoi. Sans texte, elle
 * rend la consigne à celui du code.
 */
final readonly class PromptVersion
{
    /**
     * @param string $prompt le nom de la consigne
     * @param string $origin le texte du code au moment de l'enregistrement, qui dit plus tard ce que le
     *                       code a changé depuis
     */
    public function __construct(
        public string $id,
        public string $prompt,
        public \DateTimeImmutable $savedAt,
        public string $author,
        public ?string $note,
        public ?string $text,
        public string $origin,
    ) {
    }
}
