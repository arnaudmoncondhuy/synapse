<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une consigne que l'application laisse modifier dans les pages de suivi : son texte de départ,
 * écrit dans le code, les usages qui l'envoient, et ses variables. Une tâche dont la consigne tient
 * en plusieurs morceaux déclare une consigne par morceau, dans l'ordre où ils partent.
 *
 * Le texte de départ sert tant que personne ne l'a changé ({@see Prompts}).
 */
final readonly class Prompt
{
    public const int NAME_LENGTH = 64;

    /** La longueur la plus grande d'un texte enregistré, en signes. */
    public const int LONGEST = 60_000;

    private const string PLACE = '/\{\{\s*([^{}]*?)\s*\}\}/u';

    /** @var list<Purpose> */
    public array $purposes;

    /**
     * @param string                $name      son nom stable, qui range ses versions et fait son adresse
     * @param string                $label     son nom lisible ; le journal range sous lui ce qu'elle donne à lire
     * @param string                $text      le texte de départ
     * @param Purpose|list<Purpose> $purposes  les usages qui l'envoient
     * @param string|null           $when      quand ce morceau part, s'il ne part pas à chaque appel
     * @param list<PromptVariable>  $variables ce que l'application y pose au moment de l'appel
     * @param list<string>          $keeps     les mots du texte dont le code dépend, comme le nom d'un outil :
     *                                         les retirer demande une confirmation
     * @param list<string>          $tasks     le nom des tâches qui l'envoient, quand toutes celles de l'usage
     *                                         ne le font pas ; aucune : toutes
     * @param string|null           $advice    ce qu'il faut faire après un changement, rappelé à qui la modifie
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $text,
        Purpose|array $purposes,
        public ?string $when = null,
        public array $variables = [],
        public array $keeps = [],
        public array $tasks = [],
        public ?string $advice = null,
    ) {
        $this->purposes = \is_array($purposes) ? $purposes : [$purposes];

        if (1 !== preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $name) || \strlen($name) > self::NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Une consigne se nomme en minuscules, chiffres, points et tirets, en %d caractères au plus : « %s » ne convient pas.', self::NAME_LENGTH, $name));
        }

        if ('' === trim($label) || mb_strlen($label) > Brief::NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('La consigne « %s » a un nom lisible, en %d caractères au plus.', $name, Brief::NAME_LENGTH));
        }

        if ([] === $this->purposes) {
            throw new \InvalidArgumentException(\sprintf('La consigne « %s » dit quel usage l\'envoie.', $name));
        }

        $faults = [...$this->faultsOf($text), ...array_map(static fn (string $kept): string => \sprintf('« %s » doit y rester, et n\'y est pas', $kept), array_filter($keeps, static fn (string $kept): bool => !str_contains($text, $kept)))];

        if ([] !== $faults) {
            throw new \InvalidArgumentException(\sprintf('Le texte de départ de la consigne « %s » ne convient pas : %s', $name, implode(' ; ', $faults)));
        }
    }

    /**
     * Si cette tâche envoie la consigne ; sans nom de tâche, si l'usage à lui seul le dit.
     */
    public function leavesWith(Purpose $purpose, ?string $task = null): bool
    {
        return \in_array($purpose, $this->purposes, true) && ([] === $this->tasks || null !== $task && \in_array($task, $this->tasks, true));
    }

    /**
     * Ce qui empêche ce texte de servir : il est vide, mal encodé, trop long, ou pose une variable
     * que l'application ne connaît pas.
     *
     * @return list<string>
     */
    public function faultsOf(string $text): array
    {
        if ('' === trim($text)) {
            return ['La consigne est vide.'];
        }

        if (!mb_check_encoding($text, 'UTF-8')) {
            return ['La consigne porte des caractères qui ne se lisent pas : elle s\'écrit en UTF-8.'];
        }

        $faults = [];

        if (mb_strlen($text) > self::LONGEST) {
            $faults[] = \sprintf('La consigne compte plus de %d signes.', self::LONGEST);
        }

        foreach (array_diff(self::placesIn($text), array_column($this->variables, 'name')) as $unknown) {
            $faults[] = \sprintf('La variable « {{ %s }} » n\'existe pas pour cette consigne.', $unknown);
        }

        return $faults;
    }

    /**
     * Ce que ce texte n'a plus et que le texte de départ portait : une variable, ou un mot dont le
     * code dépend.
     *
     * @return list<string>
     */
    public function lossesOf(string $text): array
    {
        $losses = [];

        foreach (array_diff(self::placesIn($this->text), self::placesIn($text)) as $gone) {
            $losses[] = \sprintf('La variable « {{ %s }} » n\'y est plus : le modèle ne lira plus cette valeur.', $gone);
        }

        foreach ($this->keeps as $kept) {
            if (!str_contains($text, $kept)) {
                $losses[] = \sprintf('« %s » n\'y est plus, et l\'application s\'en sert.', $kept);
            }
        }

        return $losses;
    }

    /**
     * Le texte découpé à ses variables : tour à tour ce qui est écrit, et la variable posée là.
     *
     * @return list<array{text: string, variable: ?PromptVariable}>
     */
    public function pieces(string $text): array
    {
        $variables = array_column($this->variables, null, 'name');
        $pieces = [];
        $cursor = 0;
        preg_match_all(self::PLACE, $text, $places, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);

        foreach ($places as $place) {
            $variable = $variables[$place[1][0]] ?? null;

            if (null === $variable) {
                continue;
            }

            [$written, $at] = $place[0];

            if ($at > $cursor) {
                $pieces[] = ['text' => substr($text, $cursor, $at - $cursor), 'variable' => null];
            }

            $pieces[] = ['text' => $written, 'variable' => $variable];
            $cursor = $at + \strlen($written);
        }

        if ($cursor < \strlen($text)) {
            $pieces[] = ['text' => substr($text, $cursor), 'variable' => null];
        }

        return $pieces;
    }

    /**
     * Le texte tel que l'aperçu le montre, chaque variable remplacée par son exemple.
     */
    public function preview(string $text): string
    {
        return implode('', array_map(static fn (array $piece): string => $piece['variable']->example ?? $piece['text'], $this->pieces($text)));
    }

    /**
     * @return list<string>
     */
    private static function placesIn(string $text): array
    {
        preg_match_all(self::PLACE, $text, $places);

        return array_values(array_unique($places[1]));
    }
}
