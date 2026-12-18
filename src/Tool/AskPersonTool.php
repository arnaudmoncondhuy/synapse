<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\EndsAnswer;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Pose une question à la personne et clôt la réponse : rien ne se fait sur une supposition quand
 * la personne seule peut trancher.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('ask_person', 'Pose une question à la personne et termine ta réponse, quand une chose qu\'elle seule peut trancher manque pour continuer (un choix, une précision, une confirmation). Une seule question, courte et claire, avec au besoin les choix possibles. Ne l\'appelle pas pour ce qu\'un autre outil peut trouver.', effectHints: new ToolEffectHints(readOnlyHint: true, openWorldHint: false))]
final class AskPersonTool implements EndsAnswer
{
    /**
     * @param string $question la question, telle que la personne la lira
     */
    public function __invoke(string $question): string
    {
        return trim($question);
    }
}
