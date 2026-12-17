<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\Agent\ToolFiles;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Message\Content\Document;

#[AsTool('show_file', 'Montre le devis.')]
final class ShowFileTool
{
    public function __invoke(): ToolFiles
    {
        return new ToolFiles('Voici le devis.', [new Document('%PDF-1.4 devis', 'application/pdf', 'devis.pdf')]);
    }
}
