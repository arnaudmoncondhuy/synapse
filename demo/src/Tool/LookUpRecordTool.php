<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo\Tool;

use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\ToolStep;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('look_up_record', 'Lit la fiche d\'un dossier.')]
#[ToolStep('Je lis la fiche du dossier')]
final class LookUpRecordTool
{
    public function __invoke(string $reference): string
    {
        usleep(900_000);

        return \sprintf('Dossier %s : panne d\'imprimante chez Mme Martin, ouvert le 2 décembre, réparé le 9.', $reference);
    }
}
