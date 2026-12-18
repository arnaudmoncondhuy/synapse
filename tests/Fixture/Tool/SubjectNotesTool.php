<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\FromContext;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Un outil qui lit les notes du sujet du fil : le sujet vient de la réponse, jamais du modèle.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('subject_notes', 'Lit les notes du sujet.', effectHints: new ToolEffectHints(readOnlyHint: true))]
final class SubjectNotesTool
{
    /** @var list<string> */
    public array $read = [];

    /**
     * @param string $topic   ce qu'on cherche dans les notes
     * @param string $subject le sujet du fil
     */
    public function __invoke(string $topic, #[FromContext(FromContext::SUBJECT)] string $subject): string
    {
        $this->read[] = $subject;

        return 'Notes de '.$subject.' sur '.$topic.'.';
    }
}
