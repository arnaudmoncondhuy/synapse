<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Ceiling;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\PlatformInterface;

/**
 * Ce qu'une application a déclaré d'un agent, prêt à servir.
 */
final readonly class AgentDefinition
{
    /**
     * @param string               $instructionsPath le fichier de la consigne
     * @param non-empty-string     $model
     * @param ?Actor               $actsAs           le compte de service sous lequel l'agent agit quand personne
     *                                               ne lui parle
     * @param ?DailyCeiling        $dailyCeiling     ce qu'il peut lancer et dépenser en une journée
     * @param ApprovalRule         $approval         lesquels de ses gestes attendent la décision d'une personne
     * @param array<string, mixed> $options          les réglages propres au fournisseur, passés tels quels
     */
    public function __construct(
        public string $name,
        private string $instructionsPath,
        public PlatformInterface $platform,
        public string $model,
        public array $options,
        public Price $price,
        public Ceiling $ceiling,
        public ToolboxInterface $toolbox,
        public ?Actor $actsAs = null,
        public ?DailyCeiling $dailyCeiling = null,
        public ApprovalRule $approval = new ApprovalRule(ApprovalScope::Nothing),
    ) {
    }

    /**
     * La consigne, relue à chaque appel : la corriger n'oblige pas à redémarrer un worker.
     */
    public function instructions(): string
    {
        $instructions = @file_get_contents($this->instructionsPath);

        if (false === $instructions) {
            throw new \RuntimeException(\sprintf('La consigne de l\'agent « %s » est illisible : %s.', $this->name, $this->instructionsPath));
        }

        return trim($instructions);
    }
}
