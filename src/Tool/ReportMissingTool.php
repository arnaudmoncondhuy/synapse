<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\LeavesNoTrace;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\MissingReport;
use ArnaudMoncondhuy\Synapse\MissingReports;
use ArnaudMoncondhuy\Synapse\SecretMask;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Psr\Clock\ClockInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;
use Symfony\Component\Uid\Uuid;

/**
 * Note ce qui a manqué au modèle pour aider. Le texte s'écrit sans ses secrets, et coupé.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('report_missing', 'Signale ce qui t\'a manqué pour aider la personne : un outil, une donnée ou un geste que tu n\'as pas. Dis en une ou deux phrases ce qui manquait et à quoi cela aurait servi, sans recopier de donnée personnelle. Le signalement est relu pour améliorer l\'application ; il ne règle rien tout de suite, et ne remplace pas ta réponse.', effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false, openWorldHint: false))]
final readonly class ReportMissingTool implements LeavesNoTrace, Labeled
{
    public static function label(): string
    {
        return 'Signaler ce qui manque';
    }

    public function __construct(
        private MissingReports $reports,
        private RunScope $scope,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string $missing ce qui manquait, et à quoi cela aurait servi
     */
    public function __invoke(string $missing): string
    {
        $text = SecretMask::cut(SecretMask::hide(trim($missing)), MissingReport::MAX_LENGTH);

        if ('' === $text) {
            return 'Rien n\'a été noté : le signalement était vide.';
        }

        $context = $this->scope->context();
        $purpose = $this->scope->purpose();

        $this->reports->add(new MissingReport(
            Uuid::v7()->toRfc4122(),
            $this->clock->now(),
            $text,
            null === $purpose ? null : (string) $purpose->value,
            $context?->account,
            $context?->run,
        ));

        return 'C\'est noté. Continue ta réponse avec ce que tu as.';
    }
}
