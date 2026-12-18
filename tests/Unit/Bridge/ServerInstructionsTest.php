<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ServerInstructions;
use ArnaudMoncondhuy\Synapse\Safeguards;
use ArnaudMoncondhuy\Synapse\Tool\GuideBook;
use PHPUnit\Framework\TestCase;

final class ServerInstructionsTest extends TestCase
{
    public function testAnAgentReadsAtConnectionTheApplicationTextThenItsGuidesThenTheSafeguards(): void
    {
        $directory = sys_get_temp_dir().'/synapse-test/guides-'.bin2hex(random_bytes(4));
        mkdir($directory, 0o777, true);
        file_put_contents($directory.'/find-notes.md', "# Quand la personne cherche une note.\n\nOuvrir search.");
        file_put_contents($directory.'/ask-a-question.md', "Quand une chose reste floue.\n");

        $text = new ServerInstructions("Ce serveur ouvre les notes de la personne.\n", Safeguards::BLOCK, new GuideBook($directory)->index(...))->text();

        self::assertStringStartsWith("Ce serveur ouvre les notes de la personne.\n\n".ServerInstructions::GUIDES."\n- `ask-a-question` : Quand une chose reste floue.\n- `find-notes` : Quand la personne cherche une note.\n\n", $text);
        self::assertStringEndsWith("\n\n".trim(Safeguards::BLOCK), $text);
        self::assertSame(trim(Safeguards::BLOCK), new ServerInstructions('', Safeguards::BLOCK)->text(), 'sans texte ni fiches, il reste les protections');
    }
}
