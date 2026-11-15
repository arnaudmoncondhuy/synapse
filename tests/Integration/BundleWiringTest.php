<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use ArnaudMoncondhuy\Synapse\EntryKind;
use ArnaudMoncondhuy\Synapse\RunStatus;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Shelf;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use ArnaudMoncondhuy\Synapse\ThreadStore;
use PHPUnit\Framework\TestCase;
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

            $run = $synapse->drive($synapse->start('librarian', 'Bonjour ?')->id);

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
