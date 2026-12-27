<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ServerInstructions;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\Safeguards;
use ArnaudMoncondhuy\Synapse\ServerWording;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use ArnaudMoncondhuy\Synapse\Tool\GuideBook;
use PHPUnit\Framework\TestCase;

final class ServerInstructionsTest extends TestCase
{
    public function testAnAgentReadsAtConnectionTheApplicationTextThenItsGuidesThenTheSafeguards(): void
    {
        $directory = SynapseTestKernel::folder().'/guides-'.bin2hex(random_bytes(4));
        mkdir($directory, 0o777, true);
        file_put_contents($directory.'/find-notes.md', "# Quand la personne cherche une note.\n\nOuvrir search.");
        file_put_contents($directory.'/ask-a-question.md', "Quand une chose reste floue.\n");

        $text = new ServerInstructions("Ce serveur ouvre les notes de la personne.\n", Safeguards::BLOCK, new GuideBook($directory)->index(...))->text();

        self::assertStringStartsWith("Ce serveur ouvre les notes de la personne.\n\n".ServerInstructions::GUIDES."\n- `ask-a-question` : Quand une chose reste floue.\n- `find-notes` : Quand la personne cherche une note.\n\n", $text);
        self::assertStringEndsWith("\n\n".trim(Safeguards::BLOCK), $text);
        self::assertSame(trim(Safeguards::BLOCK), new ServerInstructions('', Safeguards::BLOCK)->text(), 'sans texte ni fiches, il reste les protections');
    }

    public function testTheSafeguardsOfTheServerFollowTheSettings(): void
    {
        $read = static function (array $protections): string {
            $store = new InMemorySettingsStore();
            $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize(['protections' => $protections] + [
                'roles' => ['light' => ['model' => 'm']],
                'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]]]],
            ])));

            return new ServerInstructions('Ce serveur ouvre les notes.', Safeguards::BLOCK, protections: new Protections($store))->text();
        };

        self::assertSame("Ce serveur ouvre les notes.\n\n".Safeguards::BLOCK, $read([]));
        self::assertSame('Ce serveur ouvre les notes.', $read(['safeguards' => 'off']));
        self::assertStringEndsWith(Safeguards::PRIVATE_SEARCH, $read(['private_search' => 'off']));
    }

    public function testTheApplicationNamesTheAssistantInTheInstructionsAndTheGuidesWhoseHeaderSaysWhenToOpenThem(): void
    {
        $directory = SynapseTestKernel::folder().'/guides-'.bin2hex(random_bytes(4));
        mkdir($directory, 0o777, true);
        file_put_contents($directory.'/keep-a-fact.md', "---\ntitle: Retenir un fait\nwhen: Quand la personne dit une chose que %assistant% doit retenir.\n---\n%assistant% retient les faits.\n");
        $wording = new class implements ServerWording {
            public function words(): array
            {
                return ['%assistant%' => 'Alfred'];
            }

            public function addendum(): string
            {
                return 'Comptes : anne, paul.';
            }
        };
        $guides = new GuideBook($directory, $wording);

        $text = new ServerInstructions('Ce serveur ouvre %assistant%.', Safeguards::BLOCK, $guides->index(...), $wording)->text();

        self::assertStringStartsWith("Ce serveur ouvre Alfred.\n\n".ServerInstructions::GUIDES."\n- `keep-a-fact` : Quand la personne dit une chose que Alfred doit retenir.\n\nComptes : anne, paul.\n\n", $text);
        self::assertStringContainsString('Alfred retient les faits.', (string) $guides->read('keep-a-fact'));
    }
}
