<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Agent\Trial\Bench;
use ArnaudMoncondhuy\Synapse\Agent\Trial\FieldExpectation;
use ArnaudMoncondhuy\Synapse\Agent\Trial\FormattedBench;
use ArnaudMoncondhuy\Synapse\Agent\Trial\FormattedCase;
use ArnaudMoncondhuy\Synapse\Agent\Trial\TrialCase;
use ArnaudMoncondhuy\Synapse\Agent\Trial\TrialRun;
use ArnaudMoncondhuy\Synapse\Bridge\Report\DailyReport;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\TrialCall;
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
 * Un appel à format fixe se joue aussi, et se juge champ par champ, sans IA : un appel de
 * l'application ({@see TrialCall}), par son nom et ce qu'il reçoit,
 *
 *     - nom: Une note datée
 *       appel: lire_note
 *       entree: {texte: Rappeler le garage vendredi}
 *       attendu:
 *         champs:
 *           titre: {contient: [garage], sans: [vendredi]}
 *           echeance: {au_plus: +7 days, vide: false}
 *
 * ou un appel écrit dans le cas, par un usage, une consigne, un message et le schéma JSON de la
 * réponse (`format`). Un champ attendu vaut une valeur, ou dit `egal`, `contient`, `sans`,
 * `au_plus`, `au_moins` (une date, relative ou non, ou un nombre) et `vide`.
 *
 * Chaque appel coûte : le total s'affiche à la fin.
 */
#[AsCommand(name: 'synapse:bench', description: 'Joue un banc d\'essai de l\'assistant, écrit en YAML, contre la vraie IA.')]
final class BenchCommand extends Command
{
    private const array KEYS = ['nom', 'usage', 'message', 'consigne', 'sujet', 'attendu'];

    private const array EXPECTATIONS = ['dit', 'ne_dit_pas', 'outils', 'outils_sans', 'reponse'];

    private const array FORMATTED_KEYS = ['nom', 'appel', 'entree', 'usage', 'message', 'consigne', 'format', 'attendu'];

    private const array FIELD_CHECKS = ['egal', 'contient', 'sans', 'au_plus', 'au_moins', 'vide'];

    /**
     * @param class-string<Purpose&\BackedEnum> $purposes
     */
    public function __construct(
        private readonly Bench $bench,
        private readonly SettingsStore $settings,
        private readonly string $purposes,
        private readonly ?FormattedBench $formatted = null,
    ) {
        parent::__construct();
    }

    /**
     * Les cas d'un fichier, vérifiés : un cas mal écrit arrête tout plutôt que de passer pour réussi.
     *
     * @param class-string<Purpose&\BackedEnum> $purposes
     *
     * @return list<TrialCase|FormattedCase>
     */
    public static function casesIn(string $yaml, string $purposes): array
    {
        $raw = Yaml::parse($yaml, Yaml::PARSE_DATETIME);

        if (!\is_array($raw) || !array_is_list($raw) || [] === $raw) {
            throw new \UnexpectedValueException('Le banc d\'essai est une liste de cas.');
        }

        $cases = [];

        foreach ($raw as $index => $case) {
            $name = \is_array($case) && \is_string($case['nom'] ?? null) ? $case['nom'] : 'cas '.($index + 1);

            if (\is_array($case) && (isset($case['appel']) || isset($case['format']))) {
                $cases[] = self::formattedCase($case, $name, $purposes);

                continue;
            }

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
     * @param array<mixed>                      $case
     * @param class-string<Purpose&\BackedEnum> $purposes
     */
    private static function formattedCase(array $case, string $name, string $purposes): FormattedCase
    {
        if ([] !== array_diff(array_keys($case), self::FORMATTED_KEYS)) {
            throw new \UnexpectedValueException(\sprintf('« %s » : un cas à format fixe ne connaît que les clés %s.', $name, implode(', ', self::FORMATTED_KEYS)));
        }

        $expected = $case['attendu'] ?? null;
        $fields = \is_array($expected) && [] === array_diff(array_keys($expected), ['champs']) ? ($expected['champs'] ?? null) : null;

        if (!\is_array($fields) || [] === $fields) {
            throw new \UnexpectedValueException(\sprintf('« %s » : « attendu » d\'un cas à format fixe ne connaît que « champs », la valeur attendue de chaque champ.', $name));
        }

        $checks = [];

        foreach ($fields as $field => $check) {
            if (\is_array($check) && [] !== array_diff(array_keys($check), self::FIELD_CHECKS)) {
                throw new \UnexpectedValueException(\sprintf('« %s » : le champ « %s » ne se juge que par %s.', $name, $field, implode(', ', self::FIELD_CHECKS)));
            }

            $checks[] = \is_array($check)
                ? new FieldExpectation(
                    (string) $field,
                    self::bound($check['egal'] ?? null),
                    self::words($check['contient'] ?? []),
                    self::words($check['sans'] ?? []),
                    self::bound($check['au_plus'] ?? null),
                    self::bound($check['au_moins'] ?? null),
                    \is_bool($check['vide'] ?? null) ? $check['vide'] : null,
                )
                : new FieldExpectation((string) $field, self::bound($check), empty: null === $check ? true : null);
        }

        $purpose = null;

        if (!isset($case['appel'])) {
            $purpose = $purposes::tryFrom(\is_string($case['usage'] ?? null) ? $case['usage'] : '');

            if (!$purpose instanceof Purpose || !\is_array($case['format']) || !\is_string($case['message'] ?? null)) {
                throw new \UnexpectedValueException(\sprintf('« %s » : un appel écrit dans le cas a un usage de l\'application, un message et un format (le schéma JSON de la réponse).', $name));
            }
        }

        $input = self::plain($case['entree'] ?? []);

        try {
            return new FormattedCase(
                $name,
                $checks,
                isset($case['appel']) ? (string) $case['appel'] : null,
                \is_array($input) ? array_combine(array_map(strval(...), array_keys($input)), array_values($input)) : [],
                $purpose,
                \is_string($case['consigne'] ?? null) ? $case['consigne'] : '',
                \is_string($case['message'] ?? null) ? $case['message'] : '',
                isset($case['appel']) || !\is_array($case['format']) ? null : array_combine(array_map(strval(...), array_keys($case['format'])), array_values($case['format'])),
            );
        } catch (\InvalidArgumentException $wrong) {
            throw new \UnexpectedValueException($wrong->getMessage(), previous: $wrong);
        }
    }

    /**
     * Ce que reçoit un appel, ses dates en texte (« 2026-12-25 »).
     */
    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            \is_array($value) => array_map(self::plain(...), $value),
            default => $value,
        };
    }

    /**
     * Une valeur attendue, en texte : une date écrite sans guillemets se lit comme une date.
     */
    private static function bound(mixed $value): ?string
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value) => (string) $value,
            default => null,
        };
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
            $cases = array_values(array_filter($cases, static fn (TrialCase|FormattedCase $case): bool => str_contains(mb_strtolower($case->name), mb_strtolower($only))));
        }

        $assistantCases = array_values(array_filter($cases, static fn (TrialCase|FormattedCase $case): bool => $case instanceof TrialCase));
        $formattedCases = array_values(array_filter($cases, static fn (TrialCase|FormattedCase $case): bool => $case instanceof FormattedCase));

        if ([] !== $formattedCases && null === $this->formatted) {
            $output->writeln('<error>Ce banc joue des appels à format fixe, que l\'application n\'offre pas.</error>');

            return Command::FAILURE;
        }

        /** @var list<string> $asked */
        $asked = $input->getOption('modele');
        $settings = $this->settings->current()?->settings();
        $unknown = array_values(array_filter($asked, static fn (string $model): bool => null === $settings?->model($model)));

        if ([] !== $unknown) {
            $output->writeln(\sprintf('<error>Ces modèles ne sont pas dans les réglages : %s.</error>', implode(', ', $unknown)));

            return Command::FAILURE;
        }

        $models = [] === $asked ? [null] : $asked;
        $runs = [
            ...([] === $assistantCases ? [] : $this->bench->play($assistantCases, $models)),
            ...([] === $formattedCases ? [] : $this->formatted->play($formattedCases, $models)),
        ];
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
        $value = \is_array($value) ? $value : [$value];

        return array_values(array_filter(array_map(self::bound(...), $value), \is_string(...)));
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $text);
    }
}
