<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Engine\Agents;
use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\RunStatus;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Shelf;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Silent;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use ArnaudMoncondhuy\Synapse\Thinking;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * Le moteur éprouvé branché, dans un vrai noyau : ce qui se monte, et ce qui refuse de démarrer.
 */
final class BundleWiringTest extends TestCase
{
    private const array TIER = ['model' => 'scripted', 'price' => ['input' => 1.0, 'output' => 5.0]];
    private const array CEILING = ['cost' => 0.10, 'steps' => 5, 'minutes' => 1];

    private string $instructions;

    protected function setUp(): void
    {
        $this->instructions = sys_get_temp_dir().'/synapse-wiring-instructions.md';
        file_put_contents($this->instructions, 'Tu tiens une bibliothèque.');
    }

    protected function tearDown(): void
    {
        @unlink($this->instructions);
    }

    public function testADeclaredAgentAnswersThroughTheContainer(): void
    {
        $kernel = new SynapseTestKernel([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['librarian' => ['instructions' => $this->instructions, 'tier' => 'standard', 'tools' => ['count_copies'], 'ceiling' => self::CEILING]],
        ], [Shelf::class]);
        $kernel->boot();

        try {
            $synapse = $kernel->getContainer()->get(Synapse::class);
            $store = $kernel->getContainer()->get(ThreadStore::class);
            self::assertInstanceOf(Synapse::class, $synapse);
            self::assertInstanceOf(ThreadStore::class, $store);

            $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?', Actor::person('claire'))->id);

            self::assertSame(RunStatus::Completed, $run->status);
            self::assertSame(EntryKind::AssistantMessage, $store->entries($run->threadId)[1]->kind);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testAnAgentNamingAnUnknownTierStopsTheCompilation(): void
    {
        $refusal = $this->refusalOf(fn () => $this->boot([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['librarian' => ['instructions' => $this->instructions, 'tier' => 'strong', 'ceiling' => self::CEILING]],
        ]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('nomme le cran « strong », qui n\'existe pas (crans déclarés : standard)', $refusal->getMessage());
    }

    public function testAnAgentWithoutInstructionsStopsTheCompilation(): void
    {
        $refusal = $this->refusalOf(fn () => $this->boot([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['librarian' => ['instructions' => 'agents/nowhere.md', 'tier' => 'standard', 'ceiling' => self::CEILING]],
        ]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('n\'a pas de consigne : le fichier « agents/nowhere.md » n\'existe pas', $refusal->getMessage());
    }

    public function testAnAgentNamingAnUnknownToolStopsTheCompilation(): void
    {
        $refusal = $this->refusalOf(fn () => $this->boot([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['librarian' => ['instructions' => $this->instructions, 'tier' => 'standard', 'tools' => ['fly_away'], 'ceiling' => self::CEILING]],
        ], [Shelf::class]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString("l'agent « librarian » nomme l'outil « fly_away »\nOutils déclarés : burn_shelf, count_copies, lend_copy.", $refusal->getMessage());
    }

    public function testAnAgentWithoutCeilingStopsTheCompilation(): void
    {
        $refusal = $this->refusalOf(fn () => $this->boot([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['librarian' => ['instructions' => $this->instructions, 'tier' => 'standard']],
        ]));

        self::assertInstanceOf(InvalidConfigurationException::class, $refusal);
        self::assertStringContainsString('ceiling', $refusal->getMessage());
    }

    public function testATierWithoutPriceStopsTheCompilation(): void
    {
        $refusal = $this->refusalOf(fn () => $this->boot(['tiers' => ['standard' => ['model' => 'scripted']]]));

        self::assertInstanceOf(InvalidConfigurationException::class, $refusal);
        self::assertStringContainsString('price', $refusal->getMessage());
    }

    public function testAnApplicationWithNowhereToWriteStopsTheCompilation(): void
    {
        $refusal = $this->refusalOf(static fn () => (new SynapseTestKernel(store: false))->boot());

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('Le moteur n\'a nulle part où écrire ses fils', $refusal->getMessage());
    }

    public function testARunHandedToTheQueueIsDrivenByItsHandler(): void
    {
        $kernel = new SynapseTestKernel([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['return_desk' => [
                'instructions' => $this->instructions,
                'tier' => 'standard',
                'ceiling' => self::CEILING,
                'acts_as' => 'return-desk',
                'daily_ceiling' => ['runs' => 10, 'cost' => 1.0],
            ]],
        ], messenger: true);
        $kernel->boot();

        try {
            $synapse = $kernel->getContainer()->get(Synapse::class);
            $store = $kernel->getContainer()->get(ThreadStore::class);
            self::assertInstanceOf(Synapse::class, $synapse);
            self::assertInstanceOf(ThreadStore::class, $store);

            $run = $synapse->start('return_desk', 'Un livre est rendu.', key: 'return:42');
            $synapse->defer($run->id);

            // Sans routage, la file remet le message sur-le-champ : le travail est déjà mené.
            $run = $store->run($run->id);
            self::assertSame(RunStatus::Completed, $run?->status);
            self::assertSame('return-desk', $run->actor->identifier);
            self::assertTrue($run->actor->isService);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testAnAgentActingAloneWithoutADailyCeilingStopsTheCompilation(): void
    {
        $refusal = $this->refusalOf(fn () => $this->boot([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['return_desk' => ['instructions' => $this->instructions, 'tier' => 'standard', 'ceiling' => self::CEILING, 'acts_as' => 'return-desk']],
        ]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('agit seul sous le compte « return-desk » sans plafond du jour', $refusal->getMessage());
    }

    public function testAnApplicationWithoutAJudgeOfRightsStopsTheCompilation(): void
    {
        $refusal = $this->refusalOf(static fn () => (new SynapseTestKernel(gate: false))->boot());

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('Aucun juge des droits n\'est branché', $refusal->getMessage());
    }

    public function testAToolThatDoesNotSayItsEffectStopsTheCompilation(): void
    {
        $refusal = $this->refusalOf(fn () => $this->boot([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['librarian' => ['instructions' => $this->instructions, 'tier' => 'standard', 'tools' => ['shrug', 'scribble'], 'ceiling' => self::CEILING]],
        ], [Silent::class]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('« shrug » ('.Silent::class.') ne dit pas s\'il lit ou s\'il écrit', $refusal->getMessage());
        self::assertStringContainsString('« scribble » ('.Silent::class.') écrit sans dire si son geste se rattrape', $refusal->getMessage());
    }

    public function testAnAgentThatWritesWithoutAnApprovalRuleStopsTheCompilation(): void
    {
        $agent = ['instructions' => $this->instructions, 'tier' => 'standard', 'tools' => ['count_copies', 'lend_copy'], 'ceiling' => self::CEILING];

        $refusal = $this->refusalOf(fn () => $this->boot(['tiers' => ['standard' => self::TIER], 'agents' => ['librarian' => $agent]], [Shelf::class]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('l\'agent « librarian » a des outils qui écrivent (lend_copy)', $refusal->getMessage());

        $refusal = $this->refusalOf(fn () => $this->boot(['tiers' => ['standard' => self::TIER], 'agents' => ['librarian' => $agent + ['approval' => ['for' => 'writes']]]], [Shelf::class]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('fait attendre des gestes sans dire combien de temps', $refusal->getMessage());

        $this->boot(['tiers' => ['standard' => self::TIER], 'agents' => ['librarian' => $agent + ['approval' => ['for' => 'nothing']]]], [Shelf::class]);
        $this->boot(['tiers' => ['standard' => self::TIER], 'agents' => ['librarian' => $agent + ['approval' => ['for' => 'writes', 'hours' => 24]]]], [Shelf::class]);
    }

    public function testAToolThatDescribesItsGestureIsHandedToItsAgent(): void
    {
        $kernel = new SynapseTestKernel([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['librarian' => ['instructions' => $this->instructions, 'tier' => 'standard', 'tools' => ['count_copies', 'lend_copy'], 'ceiling' => self::CEILING, 'approval' => ['for' => 'writes', 'hours' => 24]]],
        ], [Shelf::class]);
        $kernel->boot();

        try {
            $agents = $kernel->getContainer()->get(Agents::class);
            self::assertInstanceOf(Agents::class, $agents);

            $agent = $agents->get('librarian');

            self::assertSame('Prêter un exemplaire de « Germinal ».', $agent->describe(new ToolCall('', 'lend_copy', ['title' => 'Germinal'])));
            self::assertNull($agent->describe(new ToolCall('', 'fly_away', [])), 'Un outil qui ne sait pas dire son geste reste sans phrase.');
            self::assertSame(100000, $agent->summarizeAbove);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testAnAgentNamingASkillThatDoesNotExistStopsTheCompilation(): void
    {
        $agent = ['instructions' => $this->instructions, 'tier' => 'standard', 'ceiling' => self::CEILING, 'skills' => ['late_return', 'lost_book']];

        $refusal = $this->refusalOf(fn () => $this->boot([
            'tiers' => ['standard' => self::TIER],
            'skills' => ['late_return' => ['file' => 'skills/nowhere.md', 'summary' => 'Que faire d\'un retour en retard.']],
            'agents' => ['librarian' => $agent],
        ]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('la fiche « late_return » de l\'agent « librarian » n\'a pas de texte', $refusal->getMessage());
        self::assertStringContainsString('nomme la fiche « lost_book », qui n\'existe pas (fiches déclarées : late_return)', $refusal->getMessage());

        $this->boot([
            'tiers' => ['standard' => self::TIER],
            'skills' => ['late_return' => ['file' => $this->instructions, 'summary' => 'Que faire d\'un retour en retard.']],
            'agents' => ['librarian' => ['skills' => ['late_return']] + $agent],
        ]);
    }

    public function testAnAgentThatKeepsNotesNeedsSomewhereToKeepThem(): void
    {
        $refusal = $this->refusalOf(fn () => $this->boot([
            'tiers' => ['standard' => self::TIER],
            'agents' => ['librarian' => ['instructions' => $this->instructions, 'tier' => 'standard', 'ceiling' => self::CEILING, 'memory' => ['per' => 'owner']]],
        ]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('Ces agents tiennent des notes, et le moteur n\'a nulle part où les ranger : librarian.', $refusal->getMessage());
    }

    public function testAnAgentDelegatesOnlyToAgentsThatCanTakeATask(): void
    {
        $agent = ['instructions' => $this->instructions, 'tier' => 'standard', 'ceiling' => self::CEILING];

        $refusal = $this->refusalOf(fn () => $this->boot(['tiers' => ['standard' => self::TIER], 'agents' => [
            'coordinator' => $agent + ['delegates_to' => ['librarian', 'nobody', 'coordinator', 'lender']],
            'librarian' => $agent,
            'lender' => $agent + ['purpose' => 'Prête les livres.', 'tools' => ['lend_copy'], 'approval' => ['for' => 'writes', 'hours' => 1]],
        ]], [Shelf::class]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('délègue à « librarian », qui ne dit pas ce qu\'il fait', $refusal->getMessage());
        self::assertStringContainsString('délègue à « nobody », qui n\'existe pas', $refusal->getMessage());
        self::assertStringContainsString('délègue à « coordinator », qui est lui-même', $refusal->getMessage());
        self::assertStringContainsString('délègue à « lender », dont des gestes attendent une personne', $refusal->getMessage());

        $this->boot(['tiers' => ['standard' => self::TIER], 'agents' => [
            'coordinator' => $agent + ['delegates_to' => ['librarian']],
            'librarian' => $agent + ['purpose' => 'Lit le catalogue.'],
        ]]);
    }

    public function testAThinkingLevelIsTranslatedForTheModelOrStopsTheCompilation(): void
    {
        $agent = ['instructions' => $this->instructions, 'ceiling' => self::CEILING];
        $price = ['input' => 1.0, 'output' => 5.0];

        $refusal = $this->refusalOf(fn () => $this->boot([
            'tiers' => ['standard' => self::TIER + ['thinking' => 'high']],
            'agents' => ['librarian' => $agent + ['tier' => 'standard']],
        ]));

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('demande un niveau de réflexion que le moteur ne sait pas dire au modèle « scripted »', $refusal->getMessage());

        $kernel = new SynapseTestKernel([
            'tiers' => [
                'quick' => ['model' => 'gemini-test', 'price' => $price, 'thinking' => 'low', 'options' => ['generationConfig' => ['temperature' => 0.2]]],
                'plain' => ['model' => 'gemini-test', 'price' => $price],
            ],
            'agents' => [
                'quick' => $agent + ['tier' => 'quick'],
                'deep' => $agent + ['tier' => 'quick', 'thinking' => 'high'],
                'plain' => $agent + ['tier' => 'plain'],
            ],
        ]);
        $kernel->boot();

        try {
            $agents = $kernel->getContainer()->get(Agents::class);
            self::assertInstanceOf(Agents::class, $agents);

            self::assertSame(['generationConfig' => ['temperature' => 0.2, 'thinkingConfig' => ['thinkingLevel' => 'low']]], $agents->get('quick')->options);
            self::assertSame(Thinking::Low, $agents->get('quick')->thinking);
            self::assertTrue($agents->has('deep'));
            self::assertFalse($agents->has('nobody'));
            self::assertSame('high', $agents->get('deep')->options['generationConfig']['thinkingConfig']['thinkingLevel']);
            self::assertSame([], $agents->get('plain')->options);
            self::assertNull($agents->get('plain')->thinking);
        } finally {
            $kernel->shutdown();
        }
    }

    /**
     * Ce qui a empêché une application de démarrer.
     *
     * @param \Closure(): void $boot
     */
    private function refusalOf(\Closure $boot): \Throwable
    {
        try {
            $boot();
        } catch (\Throwable $refusal) {
            return $refusal;
        }

        self::fail('L\'application a démarré, alors qu\'elle devait être refusée.');
    }

    /**
     * @param array<string, mixed> $synapse
     * @param list<class-string>   $tools
     */
    private function boot(array $synapse, array $tools = []): void
    {
        (new SynapseTestKernel($synapse, $tools))->boot();
    }
}
