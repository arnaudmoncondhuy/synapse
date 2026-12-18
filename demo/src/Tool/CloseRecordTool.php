<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Gesture;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\ToolStep;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('close_record', 'Classe un dossier terminé.')]
#[ToolStep('Je classe le dossier')]
final class CloseRecordTool implements Gesture
{
    public static function describe(array $arguments): string
    {
        return \sprintf('Classer le dossier %s comme terminé.', \is_string($arguments['reference'] ?? null) ? $arguments['reference'] : '?');
    }

    public function __invoke(string $reference): string
    {
        usleep(600_000);

        return \sprintf('Dossier %s classé.', $reference);
    }
}
