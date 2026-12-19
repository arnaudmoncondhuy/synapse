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
#[AsTool('look_up_record', 'Lit la fiche d\'une réparation de l\'atelier : appareil, client, état, diagnostic. `reference` : sa référence, par exemple R-2026-031.', effectHints: new ToolEffectHints(readOnlyHint: true, openWorldHint: false))]
#[ToolStep('Je lis la fiche de la réparation')]
final class LookUpRecordTool implements Labeled
{
    public static function label(): string
    {
        return 'Consulter une fiche';
    }

    public function __invoke(string $reference): string
    {
        usleep(600_000);

        return Workshop::card($reference) ?? \sprintf('Aucune réparation ne porte la référence %s. Les références en cours : %s.', $reference, implode(', ', array_keys(Workshop::REPAIRS)));
    }
}
