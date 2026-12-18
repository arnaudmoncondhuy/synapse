<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Compose depuis les fiches de méthode une compétence à téléverser dans claude.ai : un dossier
 * qui porte `SKILL.md` — son en-tête, le texte du serveur MCP, le sommaire des fiches — et les
 * fiches elles-mêmes sous `guides/`, le tout dans une archive zip.
 *
 * Le nom s'écrit en minuscules, chiffres et tirets ; la description dit ce que fait la compétence
 * et quand s'en servir, sans balise, en 200 caractères au plus.
 */
#[AsCommand(name: 'synapse:guides:skill', description: 'Compose une compétence claude.ai depuis les fiches de méthode.')]
final class GuideSkillCommand extends Command
{
    public const int DESCRIPTION_LENGTH = 200;

    /**
     * @param \Closure(): array<string, string> $index les fiches, par nom, avec la ligne qui dit quand les ouvrir
     * @param \Closure(string): ?string         $read  le texte d'une fiche
     * @param string                            $about ce que le serveur MCP dit de lui-même
     */
    public function __construct(
        private readonly \Closure $index,
        private readonly \Closure $read,
        private readonly string $about,
    ) {
        parent::__construct();
    }

    /**
     * Les fichiers de la compétence, par chemin dans l'archive.
     *
     * @return array<string, string>
     */
    public function files(string $name, string $description): array
    {
        $index = ($this->index)();
        $summary = array_map(static fn (string $guide, string $when): string => \sprintf('- [%s](guides/%s.md) — %s', $guide, $guide, $when), array_keys($index), $index);
        $head = \sprintf("---\nname: %s\ndescription: %s\n---\n\n", $name, json_encode($description, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
        $about = '' === trim($this->about) ? '' : trim($this->about)."\n\n";
        $files = [$name.'/SKILL.md' => $head.$about."Avant d'agir, ouvrir la fiche qui correspond à la demande et suivre ses étapes :\n\n".implode("\n", $summary)."\n"];

        foreach (array_keys($index) as $guide) {
            $files[$name.'/guides/'.$guide.'.md'] = (string) ($this->read)($guide);
        }

        return $files;
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Le nom de la compétence : minuscules, chiffres et tirets.')
            ->addArgument('description', InputArgument::REQUIRED, 'Ce que fait la compétence et quand s\'en servir, en 200 caractères au plus.')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Le fichier zip à écrire, « <nom>-skill.zip » par défaut.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        $description = trim((string) $input->getArgument('description'));

        if (1 !== preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name) || \strlen($name) > 64) {
            $output->writeln('<error>Le nom s\'écrit en minuscules, chiffres et tirets, en 64 caractères au plus.</error>');

            return Command::FAILURE;
        }

        if ('' === $description || mb_strlen($description) > self::DESCRIPTION_LENGTH || 1 === preg_match('/[<>]/', $description)) {
            $output->writeln(\sprintf('<error>La description tient en %d caractères au plus, sans balise.</error>', self::DESCRIPTION_LENGTH));

            return Command::FAILURE;
        }

        if ([] === ($this->index)()) {
            $output->writeln('<error>Aucune fiche de méthode : il n\'y a rien à mettre dans la compétence.</error>');

            return Command::FAILURE;
        }

        /** @var ?string $target */
        $target = $input->getOption('output');
        $target ??= $name.'-skill.zip';
        $archive = new \ZipArchive();

        if (true !== $archive->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
            $output->writeln(\sprintf('<error>L\'archive « %s » ne s\'écrit pas.</error>', $target));

            return Command::FAILURE;
        }

        $archive->addEmptyDir($name);
        $archive->addEmptyDir($name.'/guides');

        foreach ($this->files($name, $description) as $path => $content) {
            $archive->addFromString($path, $content);
        }

        $archive->close();
        $output->writeln(\sprintf('Compétence écrite dans %s : à téléverser dans les réglages de claude.ai, rubrique Compétences.', $target));

        return Command::SUCCESS;
    }
}
