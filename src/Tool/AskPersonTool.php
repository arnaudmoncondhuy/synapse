<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\EndsAnswer;
use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\PersonQuestion;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Pose une question à la personne et clôt la réponse : rien ne se fait sur une supposition quand
 * la personne seule peut trancher. Les réponses probables, quand il y en a peu, s'offrent en
 * boutons : la personne n'a qu'à toucher la sienne, ou à écrire autre chose.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool(PersonQuestion::TOOL, 'Pose une question à la personne et termine ta réponse, quand une chose qu\'elle seule peut trancher manque pour continuer (un choix, une précision, une confirmation). Une seule question, courte et claire. Quand les réponses probables sont peu nombreuses, donne-les dans choices (quatre au plus, quelques mots chacune, écrites comme la personne les dirait : « Oui, vas-y », « Non, attends ») ; elle pourra toujours répondre autre chose. Ne l\'appelle pas pour ce qu\'un autre outil peut trouver.', effectHints: new ToolEffectHints(readOnlyHint: true, openWorldHint: false))]
final class AskPersonTool implements EndsAnswer, Labeled
{
    public static function label(): string
    {
        return 'Poser une question';
    }

    /**
     * @param string       $question la question, telle que la personne la lira
     * @param list<string> $choices  les réponses probables, que la personne pourra toucher au lieu de les écrire
     */
    public function __invoke(string $question, array $choices = []): string
    {
        return trim(Fence::undisguised($question));
    }
}
