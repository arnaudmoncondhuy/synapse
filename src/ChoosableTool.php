<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un outil qu'une personne peut régler, avec ce qu'il fait tant qu'elle n'a rien choisi.
 */
final readonly class ChoosableTool
{
    /**
     * @param string           $tool        le nom de l'outil, tel que le modèle le voit
     * @param string           $label       son nom lisible
     * @param string           $description ce qu'il fait, tel que le modèle le lit
     * @param string|null      $server      le serveur MCP distant qui le sert ; nul pour un outil de l'application
     * @param bool             $readOnly    l'outil se déclare en lecture seule
     * @param ToolConsent      $usual       ce qu'il fait quand la personne n'a rien choisi
     * @param ToolConsent|null $chosen      ce qu'elle a choisi ; nul tant qu'elle n'a rien choisi
     */
    public function __construct(
        public string $tool,
        public string $label,
        public string $description,
        public ?string $server,
        public bool $readOnly,
        public ToolConsent $usual,
        public ?ToolConsent $chosen,
    ) {
    }

    /**
     * Ce qui vaut pour la personne : son choix, sinon le comportement habituel.
     */
    public function consent(): ToolConsent
    {
        return $this->chosen ?? $this->usual;
    }
}
