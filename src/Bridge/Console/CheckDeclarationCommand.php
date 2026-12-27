<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Editing\Declaration;
use ArnaudMoncondhuy\Synapse\Purpose;
use Psr\Clock\ClockInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Juge la déclaration de l'application contre son code ({@see Declaration}) et sort en erreur sur
 * la moindre faute : une application la met dans ses contrôles d'avant l'envoi, avant que
 * `synapse:settings:import --add-missing` l'applique en production.
 */
#[AsCommand(name: 'synapse:declaration:check', description: 'Vérifie que la déclaration de l\'application à Synapse va avec son code.')]
final class CheckDeclarationCommand extends Command
{
    /**
     * @param class-string<Purpose> $purposes
     * @param list<string>          $platforms
     * @param list<string>          $regional
     * @param list<string>          $protections les protections que l'application déclare, par leur nom
     */
    public function __construct(
        private readonly string $purposes,
        private readonly array $platforms,
        private readonly ClockInterface $clock,
        private readonly array $regional = [],
        private readonly ?string $declaration = null,
        private readonly ?ToolboxInterface $toolbox = null,
        private readonly array $protections = [],
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::OPTIONAL, 'Le fichier JSON de la déclaration. Par défaut, celui de synapse.declaration.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var ?string $file */
        $file = $input->getArgument('file') ?? $this->declaration;

        if (null === $file) {
            $output->writeln('<error>Aucune déclaration à vérifier : donner son fichier, ou le nommer sous synapse.declaration.</error>');

            return Command::FAILURE;
        }

        $content = is_file($file) ? file_get_contents($file) : false;

        if (false === $content) {
            $output->writeln(\sprintf('<error>Le fichier « %s » ne se lit pas.</error>', $file));

            return Command::FAILURE;
        }

        try {
            $document = json_decode($content, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $malformed) {
            $output->writeln(\sprintf('<error>Le fichier « %s » n\'est pas du JSON valide : %s</error>', $file, $malformed->getMessage()));

            return Command::FAILURE;
        }

        if (!\is_array($document)) {
            $output->writeln('<error>Le fichier doit contenir un objet JSON.</error>');

            return Command::FAILURE;
        }

        $tools = null === $this->toolbox ? null : array_values(array_map(static fn (Tool $tool): string => $tool->getName(), $this->toolbox->getTools()));
        /** @var array<string, mixed> $document */
        $judged = Declaration::check($document, $this->purposes, $this->platforms, $this->regional, $this->clock->now(), $tools, $this->protections);

        foreach ($judged['warnings'] as $warning) {
            $output->writeln('<comment>Attention : '.$warning.'</comment>');
        }

        if ([] !== $judged['faults']) {
            $output->writeln(\sprintf('<error>La déclaration « %s » ne va pas avec le code :</error>', $file));

            foreach ($judged['faults'] as $fault) {
                $output->writeln('  - '.$fault);
            }

            return Command::FAILURE;
        }

        $output->writeln(\sprintf('La déclaration « %s » va avec le code.', $file));

        return Command::SUCCESS;
    }
}
