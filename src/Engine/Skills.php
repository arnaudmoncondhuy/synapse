<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Les fiches de méthode d'un agent : des textes qu'il ouvre quand il en a besoin.
 *
 * Le modèle n'a sous les yeux que le nom et la ligne de présentation de chaque fiche. Il lit
 * le texte d'une fiche en l'ouvrant, par un outil que le moteur lui offre.
 */
final readonly class Skills
{
    /**
     * Le nom de l'outil qui ouvre une fiche.
     */
    public const string TOOL = 'open_skill';

    /**
     * @param array<string, array{summary: string, path: string}> $skills la ligne de présentation et le
     *                                                                    fichier de chaque fiche, par nom
     */
    public function __construct(
        private array $skills = [],
    ) {
    }

    /**
     * L'outil qui ouvre une fiche. Rien, pour un agent sans fiche.
     */
    public function tool(): ?Tool
    {
        if ([] === $this->skills) {
            return null;
        }

        return new Tool(
            new ExecutionReference(self::class, 'open'),
            self::TOOL,
            'Ouvre une fiche de méthode et rend son texte : la marche à suivre pour un sujet précis. Lis la fiche avant d\'agir sur son sujet, puis suis-la.',
            [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string', 'enum' => array_keys($this->skills), 'description' => 'Le nom de la fiche.']],
                'required' => ['name'],
                'additionalProperties' => false,
            ],
            effectHints: new ToolEffectHints(readOnlyHint: true, openWorldHint: false),
        );
    }

    /**
     * Ce que la consigne dit des fiches. Rien, pour un agent sans fiche.
     */
    public function note(): string
    {
        if ([] === $this->skills) {
            return '';
        }

        $lines = [];
        foreach ($this->skills as $name => $skill) {
            $lines[] = \sprintf('- %s : %s', $name, $skill['summary']);
        }

        return "\n\nTu disposes de fiches de méthode. Quand une demande touche le sujet d'une fiche, ouvre-la avec l'outil ".self::TOOL
            ." avant d'agir, et suis ce qu'elle dit :\n".implode("\n", $lines);
    }

    /**
     * Le texte d'une fiche, relu à chaque ouverture : la corriger n'oblige pas à redémarrer un worker.
     *
     * @throws \DomainException quand l'agent n'a pas de fiche de ce nom
     */
    public function open(string $name): string
    {
        $skill = $this->skills[$name] ?? throw new \DomainException(\sprintf('Aucune fiche ne s\'appelle « %s ». Fiches disponibles : %s.', $name, [] === $this->skills ? 'aucune' : implode(', ', array_keys($this->skills))));
        $text = @file_get_contents($skill['path']);

        if (false === $text) {
            throw new \RuntimeException(\sprintf('La fiche « %s » est illisible : %s.', $name, $skill['path']));
        }

        return trim($text);
    }
}
