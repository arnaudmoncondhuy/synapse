<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\Agent\Authorship;
use ArnaudMoncondhuy\Synapse\FieldOrigins;
use ArnaudMoncondhuy\Synapse\SetBy;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

/**
 * Un outil qui fixe l'échéance d'une note, servi à l'assistant comme au serveur MCP, et qui note
 * qui l'a fixée.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('set_due', 'Fixe l\'échéance d\'une note.')]
final class SetDueTool
{
    public FieldOrigins $origins;

    /** @var list<SetBy> */
    public array $by = [];

    public function __construct(
        private readonly Authorship $authorship,
    ) {
        $this->origins = FieldOrigins::none()->with('due', SetBy::Person);
    }

    public function __invoke(string $due): string
    {
        $by = $this->authorship->current();
        $this->by[] = $by;

        if (!$this->origins->mayWrite('due', $by)) {
            return 'La personne a fixé cette échéance : elle reste.';
        }

        $this->origins = $this->origins->with('due', $by);

        return 'Échéance fixée au '.$due.'.';
    }
}
