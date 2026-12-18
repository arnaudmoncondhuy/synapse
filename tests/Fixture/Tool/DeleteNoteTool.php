<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Gesture;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('delete_note', 'Supprime une note.', effectHints: new ToolEffectHints(destructiveHint: true))]
final class DeleteNoteTool implements Gesture
{
    /** @var list<int> */
    public array $deleted = [];

    public static function describe(array $arguments): string
    {
        return \sprintf('Supprimer la note %s.', (string) json_encode($arguments['id'] ?? null));
    }

    public function __invoke(int $id): string
    {
        $this->deleted[] = $id;

        return 'Note supprimée.';
    }
}
