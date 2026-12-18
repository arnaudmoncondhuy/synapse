<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Agent\Trial\Bench;
use ArnaudMoncondhuy\Synapse\Agent\Trial\TrialCase;
use ArnaudMoncondhuy\Synapse\Agent\Trial\TrialRun;
use ArnaudMoncondhuy\Synapse\Bridge\Report\DailyReport;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Joue un banc d'essai écrit en YAML contre la vraie IA, et dit ce qui s'écarte de l'attendu.
 *
 * Le fichier est une liste de cas :
 *
 *     - nom: Le dossier en cours
 *       usage: chat
 *       consigne: Tu aides une personne à suivre ses dossiers.
 *       sujet: dossier:14
 *       message: Où en est le dossier 14 ?
 *       attendu:
 *         dit: [relance]
 *         ne_dit_pas: [je ne sais pas]
 *         outils: [look_up_record]
 *         outils_sans: [close_record]
 *         reponse: Il attend la relance du client.
 *
 * Chaque appel coûte : le total s'affiche à la fin.
 */
#[AsCommand(name: 'synapse:bench', description: 'Joue un banc d\'essai de l\'assistant, écrit en YAML, contre la vraie IA.')]
final class BenchCommand extends Command
{
    private const array KEYS = ['nom', 'usage', 'message', 'consigne', 'sujet', 'attendu'];

    private const array EXPECTATIONS = ['dit', 'ne_dit_pas', 'outils', 'outils_sans', 'reponse'];

    /**
     * @param class-string<Purpose&\BackedEnum> $purposes
     */
    public function __construct(
        private readonly Bench $bench,
        private readonly SettingsStore $settings,
        private readonly string $purposes,
    ) {
        parent::__construct();
    }

    /**
     * Les cas d'un fichier, vérifiés : un cas mal écrit arrête tout plutôt que de passer pour réussi.
     *
     * @param class-string<Purpose&\BackedEnum> $purposes
     *
     * @return list<TrialCase>
     */
    public static function casesIn(string $yaml, string $purposes): array
    {
        $raw = Yaml::parse($yaml);

        if (!\is_array($raw) || !array_is_list($raw) || [] === $raw) {
            throw new \UnexpectedValueException('Le banc d\'essai est une liste de cas.');
        }

        $cases = [];

        foreach ($raw as $index => $case) {
            $name = \is_array($case) && \is_string($case['nom'] ?? null) ? $case['nom'] : 'cas '.($index + 1);

            if (!\is_array($case) || [] !== array_diff(array_keys($case), self::KEYS) || !\is_string($case['message'] ?? null)) {
                throw new \UnexpectedValueException(\sprintf('« %s » : un cas a un nom, un usage, un message, et seulement les clés %s.', $name, implode(', ', self::KEYS)));
            }

            $purpose = $purposes::tryFrom(\is_string($case['usage'] ?? null) ? $case['usage'] : '');

            if (!$purpose instanceof Purpose) {
                throw new \UnexpectedValueException(\sprintf('« %s » : « usage » nomme un usage de l\'application.', $name));
            }

            $expected = $case['attendu'] ?? null;

            if (!\is_array($expected) || [] !== array_diff(array_keys($expected), self::EXPECTATIONS)) {
                throw new \UnexpectedValueException(\sprintf('« %s » : « attendu » ne connaît que %s.', $name, implode(', ', self::EXPECTATIONS)));
            }

            try {
                $cases[] = new TrialCase(
                    $name,
                    $purpose,
                    $case['message'],
                    \is_string($case['consigne'] ?? null) ? $case['consigne'] : '',
                    \is_string($case['sujet'] ?? null) ? $case['sujet'] : null,
                    self::words($expected['dit'] ?? []),
                    self::words($expected['ne_dit_pas'] ?? []),
                    self::words($expected['outils'] ?? []),
                    self::words($expected['outils_sans'] ?? []),
                    \is_string($expected['reponse'] ?? null) ? $expected['reponse'] : null,
                );
            } catch (\InvalidArgumentException $wrong) {
                throw new \UnexpectedValueException($wrong->getMessage(), previous: $wrong);
            }
        }

        return $cases;
    }

    /**
     * Le rapport d'un banc, en Markdown : une ligne par passage, puis le bilan de chaque modèle.
     *
     * @param list<TrialRun> $runs
     */
    public static function report(array $runs, Currency $currency): string
    {
        $lines = ["# Banc d'essai\n", '| Cas | Modèle | Verdict | Coût |', '|---|---|---|---|'];

        foreach ($runs as $run) {
            $lines[] = \sprintf('| %s | %s | %s | %s |', self::cell($run->case), self::cell($run->model ?? 'celui de l\'usage'), $run->passed() ? 'ok' : self::cell(implode(' ; ', $run->gaps)), DailyReport::money([$run->cost]));
        }

        $lines[] = "\n## Par modèle\n";
        $lines[] = '| Modèle | Réussis | Coût |';
        $lines[] = '|---|---|---|';
        $byModel = [];

        foreach ($runs as $run) {
            $byModel[$run->model ?? 'celui de l\'usage'][] = $run;
        }

        foreach ($byModel as $model => $played) {
            $lines[] = \sprintf('| %s | %d sur %d | %s |', self::cell((string) $model), \count(array_filter($played, static fn (TrialRun $run): bool => $run->passed())), \count($played), DailyReport::money([Bench::total($played, $currency)]));
        }

        return implode("\n", $lines)."\n";
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Le fichier YAML des cas.')
            ->addOption('modele', 'm', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Un modèle des réglages à essayer ; plusieurs pour les comparer. Par défaut, celui de l\'usage.')
            ->addOption('cas', null, InputOption::VALUE_REQUIRED, 'Seulement les cas dont le nom contient ces mots.')
            ->addOption('rapport', null, InputOption::VALUE_REQUIRED, 'Le fichier Markdown où écrire le rapport.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = (string) $input->getArgument('file');

        if (!is_file($file)) {
            $output->writeln(\sprintf('<error>Le fichier « %s » n\'existe pas.</error>', $file));

            return Command::FAILURE;
        }

        try {
            $cases = self::casesIn((string) file_get_contents($file), $this->purposes);
        } catch (\Throwable $wrong) {
            $output->writeln('<error>'.$wrong->getMessage().'</error>');

            return Command::FAILURE;
        }

        $only = $input->getOption('cas');

        if (\is_string($only)) {
            $cases = array_values(array_filter($cases, static fn (TrialCase $case): bool => str_contains(mb_strtolower($case->name), mb_strtolower($only))));
        }

        /** @var list<string> $asked */
        $asked = $input->getOption('modele');
        $settings = $this->settings->current()?->settings();
        $unknown = array_values(array_filter($asked, static fn (string $model): bool => null === $settings?->model($model)));

        if ([] !== $unknown) {
            $output->writeln(\sprintf('<error>Ces modèles ne sont pas dans les réglages : %s.</error>', implode(', ', $unknown)));

            return Command::FAILURE;
        }

        $runs = $this->bench->play($cases, [] === $asked ? [null] : $asked);
        $currency = $settings->exchange->reference ?? Currency::Usd;

        foreach ($runs as $run) {
            $output->writeln(\sprintf('%s  %s%s', $run->passed() ? 'ok   ' : 'ÉCART', $run->case, null === $run->model ? '' : ' — '.$run->model));

            foreach ($run->gaps as $gap) {
                $output->writeln('       '.$gap);
            }
        }

        $failed = \count(array_filter($runs, static fn (TrialRun $run): bool => !$run->passed()));
        $output->writeln(\sprintf('%d passage(s), %d écart(s), %s.', \count($runs), $failed, DailyReport::money([Bench::total($runs, $currency)])));
        $target = $input->getOption('rapport');

        if (\is_string($target)) {
            file_put_contents($target, self::report($runs, $currency));
            $output->writeln(\sprintf('Rapport écrit dans %s.', $target));
        }

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return list<string>
     */
    private static function words(mixed $value): array
    {
        return \is_array($value) ? array_values(array_map(strval(...), array_filter($value, \is_scalar(...)))) : (\is_string($value) ? [$value] : []);
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $text);
    }
}
