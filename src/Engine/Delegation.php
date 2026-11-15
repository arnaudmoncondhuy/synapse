<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Les agents à qui un agent peut confier une tâche.
 *
 * Celui qui reçoit la tâche part d'une page blanche, sur un fil à lui, et ne rend que son
 * compte rendu : ce qu'il a lu pour y arriver ne remplit pas le fil de celui qui délègue.
 */
final readonly class Delegation
{
    /**
     * Le nom de l'outil qui confie une tâche.
     */
    public const string TOOL = 'delegate';

    /**
     * @param array<string, string> $delegates ce que fait chaque agent à qui l'on peut déléguer, par nom
     */
    public function __construct(
        private array $delegates = [],
    ) {
    }

    public function allows(string $agent): bool
    {
        return isset($this->delegates[$agent]);
    }

    /**
     * L'outil qui confie une tâche. Rien, pour un agent qui ne délègue à personne.
     */
    public function tool(): ?Tool
    {
        if ([] === $this->delegates) {
            return null;
        }

        return new Tool(
            new ExecutionReference(self::class, 'tool'),
            self::TOOL,
            'Confie une tâche à un autre agent et rend son compte rendu. Il part d\'une page blanche : il ne sait rien de cet échange. Écris-lui une demande complète, qui dit ce qu\'il doit faire, sur quoi, et ce que tu attends en retour.',
            [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'enum' => array_keys($this->delegates), 'description' => 'L\'agent à qui confier la tâche.'],
                    'task' => ['type' => 'string', 'description' => 'La demande, complète et qui se comprend seule.'],
                ],
                'required' => ['agent', 'task'],
                'additionalProperties' => false,
            ],
            effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false),
        );
    }

    /**
     * Ce que la consigne dit des agents à qui déléguer. Rien, pour un agent qui ne délègue à personne.
     */
    public function note(): string
    {
        if ([] === $this->delegates) {
            return '';
        }

        $lines = [];
        foreach ($this->delegates as $name => $purpose) {
            $lines[] = \sprintf('- %s : %s', $name, $purpose);
        }

        return "\n\nTu peux confier une tâche à ces agents avec l'outil ".self::TOOL
            .". Délègue ce qui demande beaucoup de lectures ou se découpe en parts indépendantes, une part par appel :\n".implode("\n", $lines);
    }
}
