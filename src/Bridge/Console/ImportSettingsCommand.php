<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Editing\CatalogDefaults;
use ArnaudMoncondhuy\Synapse\Editing\MissingSettings;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\SettingsRejected;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Enregistre une nouvelle version des réglages depuis un fichier JSON, celui qu'écrit
 * synapse:settings:export : c'est aussi ainsi qu'on revient à une version passée.
 *
 * Avec `--add-missing`, la version en cours ne reçoit que ce que le fichier a de plus, sans rien
 * perdre de ce qui a été réglé à l'écran ({@see MissingSettings}) : c'est ainsi que la déclaration
 * d'une application arrive en production à chaque mise en ligne.
 */
#[AsCommand(name: 'synapse:settings:import', description: 'Enregistre une nouvelle version des réglages de l\'IA depuis un fichier JSON.')]
final class ImportSettingsCommand extends Command
{
    /** Combien de versions passées l'ajout relit pour savoir ce qui a été retiré ou changé à la main. */
    private const int HISTORY = 10000;

    public function __construct(
        private readonly SettingsEditor $editor,
        private readonly ?SettingsStore $store = null,
        private readonly ?Protections $protections = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Le fichier JSON des réglages.')
            ->addOption('author', null, InputOption::VALUE_REQUIRED, 'Qui enregistre. Par défaut, « console: » suivi de l\'utilisateur du système.')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Pourquoi cette version.')
            ->addOption('if-empty', null, InputOption::VALUE_NONE, 'N\'enregistre que si aucun réglage n\'existe encore : un déploiement peut l\'appeler à chaque fois sans écraser ce qui a été réglé depuis.')
            ->addOption('add-missing', null, InputOption::VALUE_NONE, 'N\'ajoute à la version en cours que ce que le fichier a de plus — préréglage, modèle, tâche, secours neufs —, sans rien écraser ni faire revenir ce qui a été retiré, et ne crée une version que si quelque chose s\'ajoute. Sans réglage encore, importe le fichier entier.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('if-empty') && null !== ($current = $this->store?->current())) {
            $output->writeln(\sprintf('Des réglages existent déjà (version %s, par %s) : rien n\'est importé.', $current->id, $current->author));

            return Command::SUCCESS;
        }

        /** @var string $file */
        $file = $input->getArgument('file');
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

        /** @var ?string $author */
        $author = $input->getOption('author');
        /** @var ?string $note */
        $note = $input->getOption('note');
        $current = $this->store?->current();
        $offBefore = $this->protections?->off() ?? [];

        if ($input->getOption('add-missing') && null !== $current) {
            /** @var array<string, mixed> $document */
            $merged = MissingSettings::merge($document, $current->document, $this->store->history(self::HISTORY));

            if ([] === $merged['added']) {
                $output->writeln(\sprintf('Rien ne manque à la version en cours (%s, par %s) : aucune version n\'est créée.', $current->id, $current->author));

                return Command::SUCCESS;
            }

            $document = $merged['document'];
            $note ??= MissingSettings::NOTE.' : '.implode(', ', $merged['added']).'.';
            $output->writeln('Ajouté à la version en cours :');

            foreach ($merged['added'] as $path) {
                $output->writeln('  + '.$path);
            }
        }

        try {
            /** @var array<string, mixed> $document */
            $version = $this->editor->save($document, $author ?? MissingSettings::IMPORT_AUTHOR.get_current_user(), $note);
        } catch (SettingsRejected $rejected) {
            $output->writeln('<error>Ces réglages ne s\'enregistrent pas :</error>');

            foreach ($rejected->faults as $fault) {
                $output->writeln('  - '.$fault);
            }

            return Command::FAILURE;
        }

        $output->writeln(\sprintf('Réglages enregistrés : version %s, par %s.', $version->id, $version->author));

        foreach (CatalogDefaults::told($document) as $taken) {
            $output->writeln('  '.$taken);
        }

        $off = $this->protections?->off() ?? [];
        $off = $input->getOption('add-missing') ? array_diff_key($off, $offBefore) : $off;

        if ([] !== $off) {
            $output->writeln('<comment>Attention : ce fichier coupe ces protections, pour toute l\'application : '.OutputFormatter::escape(implode(', ', $off)).'.</comment>');
        }

        foreach ($this->editor->warningsOfCurrent() as $warning) {
            $output->writeln('<comment>Attention : '.$warning.'</comment>');
        }

        return Command::SUCCESS;
    }
}
