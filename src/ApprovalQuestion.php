<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un appel d'outil dont il faut savoir s'il attend l'accord de la personne.
 */
final readonly class ApprovalQuestion
{
    /**
     * @param string               $tool      le nom de l'outil, tel que le modèle le voit
     * @param array<string, mixed> $arguments ce que le modèle lui demande
     * @param string               $class     la classe qui le porte
     * @param bool                 $gesture   l'outil se déclare comme un geste
     * @param bool                 $readOnly  l'outil se déclare en lecture seule
     * @param bool                 $outside   la réponse a déjà lu un texte venu du dehors
     * @param bool                 $usual     ce que le paquet ferait de lui-même, le choix de la personne compris : vrai quand l'appel attendrait l'accord
     * @param CallContext          $context   la réponse : sa personne, son sujet, son fil
     * @param string|null          $server    le serveur MCP distant qui sert l'outil ; nul pour un outil de l'application
     * @param ToolConsent|null     $consent   ce que la personne a choisi pour l'outil ; nul sans choix. « Toujours demander »
     *                                        attend l'accord quoi que dise l'application, et « Toujours autoriser » ne lève
     *                                        jamais l'accord dû après un texte venu du dehors, tant que les
     *                                        réglages le demandent ({@see Protection::OutsideApproval})
     */
    public function __construct(
        public string $tool,
        public array $arguments,
        public string $class,
        public bool $gesture,
        public bool $readOnly,
        public bool $outside,
        public bool $usual,
        public CallContext $context,
        public ?string $server = null,
        public ?ToolConsent $consent = null,
    ) {
    }
}
