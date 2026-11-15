<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Library;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Un outil comme en écrit une application : il reçoit un cas d'usage et l'appelle.
 */
#[AsTool('lend_book', 'Prête un livre.', effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false))]
final readonly class LendTool
{
    public function __construct(private LendUseCase $lend)
    {
    }

    /**
     * @param string $title le titre prêté
     */
    public function __invoke(string $title): string
    {
        return ($this->lend)($title);
    }
}
