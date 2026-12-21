<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'une personne a choisi pour un outil de l'assistant.
 */
final readonly class ToolChoice
{
    /** La longueur la plus grande d'un nom d'outil gardé. */
    public const int TOOL_LENGTH = 128;

    /**
     * @param string $tool le nom de l'outil, tel que le modèle le voit
     */
    public function __construct(
        public string $account,
        public string $tool,
        public ToolConsent $consent,
        public \DateTimeImmutable $chosenAt,
    ) {
        if ('' === $tool || \strlen($tool) > self::TOOL_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Le nom d\'un outil compte de 1 à %d octets.', self::TOOL_LENGTH));
        }
    }
}
