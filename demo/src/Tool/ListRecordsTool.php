<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Demo\Workshop;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\ToolStep;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('list_records', 'Liste les réparations en cours de l\'atelier, une ligne chacune : référence, appareil, client, état.', effectHints: new ToolEffectHints(readOnlyHint: true, openWorldHint: false))]
#[ToolStep('Je parcours les réparations en cours')]
final class ListRecordsTool implements Labeled
{
    public static function label(): string
    {
        return 'Lister les fiches';
    }

    public function __invoke(): string
    {
        usleep(400_000);
        $lines = [];

        foreach (Workshop::REPAIRS as $reference => $repair) {
            $lines[] = \sprintf('- %s : %s, %s (%s) — %s', $reference, $repair['appareil'], $repair['client'], $repair['ville'], $repair['etat']);
        }

        return implode("\n", $lines);
    }
}
