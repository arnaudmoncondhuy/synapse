<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Gesture;
use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\ToolStep;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('close_record', 'Classe une réparation terminée et facturée. `reference` : sa référence. Demande l\'accord de la personne avant d\'agir.')]
#[ToolStep('Je classe la réparation')]
final class CloseRecordTool implements Gesture, Labeled
{
    public static function label(): string
    {
        return 'Clore une fiche';
    }

    public static function describe(array $arguments): string
    {
        return \sprintf('Classer la réparation %s comme terminée.', \is_string($arguments['reference'] ?? null) ? $arguments['reference'] : '?');
    }

    public function __invoke(string $reference): string
    {
        usleep(600_000);

        return \sprintf('Réparation %s classée.', $reference);
    }
}
