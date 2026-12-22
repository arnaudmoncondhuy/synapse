<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\LendsRights;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Les outils d'un seul pas : ceux de l'application, bornés en nombre d'appels, et « conclude », qui
 * finit le pas et retient ce que le modèle a conclu.
 *
 * @internal
 */
final class Conclusion implements EndsAnswer, LendsRights, ToolAccess, ToolboxInterface
{
    public const string NAME = 'conclude';

    /** Ce que lit le modèle d'un outil appelé une fois de trop. */
    public const string LAST_CALL = 'Plus d\'outil pour ce pas : conclus maintenant, avec « conclude ».';

    private const array SCHEMA = [
        'type' => 'object',
        'properties' => [
            'state' => ['type' => 'string', 'enum' => ['done', 'still', 'waiting', 'failed'], 'description' => 'Où en est le travail.'],
            'text' => ['type' => 'string', 'description' => 'Ce que la personne lira.'],
            'notes' => ['type' => 'string', 'description' => 'Pour « still » : ce que le pas suivant doit savoir.'],
            'next' => ['type' => 'string', 'description' => 'Pour « still » : quand reprendre, « AAAA-MM-JJ HH:MM ».'],
        ],
        'required' => ['state', 'text'],
        'additionalProperties' => false,
    ];

    /** @var array<mixed>|null ce que le modèle a conclu, tel qu'il l'a écrit */
    public ?array $concluded = null;

    private int $opened = 0;

    public function __construct(
        private readonly ToolboxInterface $tools,
        private readonly ToolAccess $access,
        private readonly int $reads,
    ) {
    }

    public function getTools(): array
    {
        return [
            ...array_values(array_filter($this->tools->getTools(), static fn (Tool $tool): bool => self::NAME !== $tool->getName())),
            new Tool(new ExecutionReference(self::class, 'execute'), self::NAME, 'Finit ce pas et dit où en est le travail. Une seule fois, à la fin.', self::SCHEMA, effectHints: new ToolEffectHints(readOnlyHint: true)),
        ];
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        if (self::NAME === $toolCall->getName()) {
            $this->concluded ??= $toolCall->getArguments();

            return new ToolResult($toolCall, 'Noté.');
        }

        if (++$this->opened > $this->reads) {
            return new ToolResult($toolCall, self::LAST_CALL);
        }

        return $this->tools->execute($toolCall);
    }

    public function allows(string $tool, string $class): bool
    {
        return self::class === $class || $this->access->allows($tool, $class);
    }

    public function allowsFor(string $account, string $tool, string $class): bool
    {
        return self::class === $class || ($this->access instanceof LendsRights && $this->access->allowsFor($account, $tool, $class));
    }
}
