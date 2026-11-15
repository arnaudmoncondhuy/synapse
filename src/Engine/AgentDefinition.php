<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Briefing;
use ArnaudMoncondhuy\Synapse\Ceiling;
use ArnaudMoncondhuy\Synapse\DescribesGesture;
use ArnaudMoncondhuy\Synapse\Thinking;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;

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
     * @param Skills                          $skills           ses fiches de méthode
     * @param ?Memory                         $memory           ses notes, quand il en tient
     * @param ?Briefing                       $briefing         ce que l'application lui dit d'office du sujet d'un fil
     * @param Delegation                      $delegation       les agents à qui il peut confier une tâche
     * @param ?Thinking                       $thinking         le niveau de réflexion demandé au modèle, déjà traduit dans ses réglages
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
        public Skills $skills = new Skills(),
        public ?Memory $memory = null,
        public ?Briefing $briefing = null,
        public Delegation $delegation = new Delegation(),
        public ?Thinking $thinking = null,
    ) {
    }

    /**
     * Les outils que le moteur offre lui-même à l'agent, en plus de ceux de l'application.
     *
     * @param bool $withNotes   faux quand le fil n'a pas de carnet où ranger des notes
     * @param bool $canDelegate faux pour un travail lui-même confié par un autre : il ne délègue pas à son tour
     *
     * @return list<Tool>
     */
    public function ownTools(bool $withNotes = true, bool $canDelegate = true): array
    {
        $open = $this->skills->tool();
        $delegate = $canDelegate ? $this->delegation->tool() : null;

        return [
            ...(null === $open ? [] : [$open]),
            ...(null === $this->memory || !$withNotes ? [] : $this->memory->tools()),
            ...(null === $delegate ? [] : [$delegate]),
        ];
    }

    /**
     * Vrai quand cet outil est offert par le moteur, et non par l'application.
     */
    public function owns(string $tool): bool
    {
        foreach ($this->ownTools() as $own) {
            if ($own->getName() === $tool) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le geste que demande un appel d'outil, dit en clair. Rien, quand l'outil ne sait pas le dire.
     *
     * @throws \Throwable ce que lève l'outil quand il ne sait pas lire ces arguments
     */
    public function describe(ToolCall $call): ?string
    {
        $gesture = ($this->describers[$call->getName()] ?? null)?->describeGesture($call->getName(), $call->getArguments());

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
