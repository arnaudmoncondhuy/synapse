<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Ceiling;
use ArnaudMoncondhuy\Synapse\DescribesGesture;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * Ce qu'une application a déclaré d'un agent, prêt à servir.
 */
final readonly class AgentDefinition
{
    /**
     * @param string                          $instructionsPath le fichier de la consigne
     * @param non-empty-string                $model
     * @param ?Actor                          $actsAs           le compte de service sous lequel l'agent agit quand personne
     *                                                          ne lui parle
     * @param ?DailyCeiling                   $dailyCeiling     ce qu'il peut lancer et dépenser en une journée
     * @param ApprovalRule                    $approval         lesquels de ses gestes attendent la décision d'une personne
     * @param array<string, mixed>            $options          les réglages propres au fournisseur, passés tels quels
     * @param int                             $summarizeAbove   le nombre de tokens envoyés au modèle au-delà duquel le début
     *                                                          du fil est résumé
     * @param array<string, DescribesGesture> $describers       ceux de ses outils qui savent dire leur geste en
     *                                                          clair, par nom d'outil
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
        public int $summarizeAbove = 100_000,
        private array $describers = [],
    ) {
    }

    /**
     * Le geste que demande un appel d'outil, dit en clair. Rien, quand l'outil ne sait pas le dire.
     */
    public function describe(ToolCall $call): ?string
    {
        try {
            $gesture = ($this->describers[$call->getName()] ?? null)?->describeGesture($call->getName(), $call->getArguments());
        } catch (\Throwable) {
            // Des arguments que l'outil ne sait pas lire : il le dira lui-même quand il sera appelé.
            return null;
        }

        return null === $gesture || '' === trim($gesture) ? null : trim($gesture);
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
