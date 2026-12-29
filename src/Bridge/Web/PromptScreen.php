<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Editing\PromptEditor;
use ArnaudMoncondhuy\Synapse\Editing\TextDiff;
use ArnaudMoncondhuy\Synapse\Prompt;
use ArnaudMoncondhuy\Synapse\PromptRejected;
use ArnaudMoncondhuy\Synapse\Prompts;
use ArnaudMoncondhuy\Synapse\PromptStore;
use ArnaudMoncondhuy\Synapse\PromptVersion;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\PurposeNames;
use ArnaudMoncondhuy\Synapse\Schedule\TaskBook;
use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\Task;
use Psr\Clock\ClockInterface;

/**
 * Ce que montrent la page d'une consigne et la fiche de sa tâche, prêt à afficher : le texte qui
 * sert vraiment, ses variables, et ses versions.
 */
final readonly class PromptScreen
{
    /** Combien de versions d'une consigne la page montre. */
    public const int SHOWN = 30;

    public function __construct(
        private Prompts $prompts,
        private PromptStore $store,
        private PromptEditor $editor,
        private TaskBook $book,
        private PurposeNames $names,
        private Timing $timing,
        private ClockInterface $clock,
    ) {
    }

    public function find(string $name): ?Prompt
    {
        return $this->prompts->find($name);
    }

    /**
     * Les consignes que cette tâche envoie, pour sa fiche ; sans son nom, celles que tout l'usage envoie.
     *
     * @return list<array<string, mixed>>
     */
    public function rowsOf(Purpose $purpose, ?string $task = null): array
    {
        return array_map(fn (Prompt $prompt): array => $this->row($prompt), $this->prompts->of($purpose, $task));
    }

    /**
     * La fenêtre d'une consigne.
     *
     * @param ?string $draft ce que la zone de texte montre à la place du texte qui sert
     * @param ?string $from  la fiche d'où l'on vient, et où la fenêtre se referme ; à défaut, celle
     *                       de la première tâche qui envoie cette consigne
     *
     * @return array<string, mixed>
     */
    public function view(Prompt $prompt, ?string $draft = null, ?string $from = null): array
    {
        $tasks = $this->tasksOf($prompt);
        $serving = $this->prompts->serving($prompt);
        $saved = $this->prompts->saved($prompt);
        $current = $this->store->current()[$prompt->name] ?? null;

        return [
            'prompt' => $this->row($prompt),
            'tasks' => array_values(array_unique($tasks)),
            'card' => null !== $from && isset($tasks[$from]) ? $from : array_key_first($tasks),
            'draft' => $draft ?? PromptEditor::tidy($serving),
            'dirty' => null !== $draft && PromptEditor::tidy($draft) !== PromptEditor::tidy($serving),
            'origin' => $prompt->text,
            'modified' => null !== $saved,
            'own_changes' => null === $saved ? [] : TextDiff::between(PromptEditor::tidy($prompt->text), (string) $saved->text),
            'code_changes' => null === $saved ? [] : TextDiff::between($saved->origin, $prompt->text),
            'keeps' => $prompt->keeps,
            'advice' => $prompt->advice,
            'longest' => Prompt::LONGEST,
            'seen' => $current?->id,
            'versions' => array_map(fn (PromptVersion $version): array => [
                'id' => $version->id,
                'at' => $this->at($version),
                'author' => AdminScreen::authorLabel($version->author),
                'note' => $version->note,
                'from_code' => null === $version->text,
                'current' => $version->id === $current?->id,
            ], $this->store->history($prompt->name, self::SHOWN)),
        ];
    }

    /**
     * Le texte d'une version passée de cette consigne, ou nul quand elle n'en a pas.
     */
    public function textOf(Prompt $prompt, string $version): ?string
    {
        return array_find($this->store->history($prompt->name, self::SHOWN), static fn (PromptVersion $each): bool => $each->id === $version)?->text;
    }

    /**
     * Ce qu'il faut savoir avant de remplacer le texte d'une autre personne, enregistré depuis que
     * celle-ci a ouvert la fenêtre.
     *
     * @param mixed $seen la dernière version que montrait la fenêtre ; nulle quand le formulaire ne le dit pas
     *
     * @return list<string>
     */
    public function overtaken(Prompt $prompt, string $text, mixed $seen): array
    {
        $current = $this->store->current()[$prompt->name] ?? null;

        if (null === $seen || null === $current || $current->id === $seen || PromptEditor::tidy($text) === PromptEditor::tidy($this->prompts->serving($prompt))) {
            return [];
        }

        return [\sprintf('Cette consigne a changé pendant que vous l\'écriviez : %s l\'a enregistrée %s. Votre texte remplacerait le sien, qui resterait dans les versions.', AdminScreen::authorLabel($current->author), $this->at($current))];
    }

    /**
     * @throws PromptRejected
     */
    public function save(Prompt $prompt, string $text, string $author, ?string $note): ?PromptVersion
    {
        return $this->editor->save($prompt, $text, $author, $note);
    }

    public function restore(Prompt $prompt, string $author, ?string $note): ?PromptVersion
    {
        return $this->editor->restore($prompt, $author, $note);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Prompt $prompt): array
    {
        $saved = $this->prompts->saved($prompt);
        $serving = $this->prompts->serving($prompt);
        $adopted = null !== $saved && $saved->text === PromptEditor::tidy($prompt->text);
        $places = static fn (string $name, string $text): bool => 1 === preg_match('/\{\{\s*'.$name.'\s*\}\}/u', $text);

        return [
            'name' => $prompt->name,
            'label' => $prompt->label,
            'when' => $prompt->when,
            'pieces' => $prompt->pieces($serving),
            'variables' => array_map(static fn ($variable): array => [
                'name' => $variable->name,
                'label' => $variable->label,
                'example' => $variable->example,
                'used' => $places($variable->name, $serving),
                // Le texte du code la pose : la perdre demande une confirmation.
                'expected' => $places($variable->name, $prompt->text),
            ], $prompt->variables),
            'modified' => null === $saved ? null : ['at' => $this->at($saved), 'author' => AdminScreen::authorLabel($saved->author)],
            // Le texte enregistré pose une variable que le code n'a plus : il ne sert pas.
            'unfit' => null !== $saved && [] !== $prompt->faultsOf((string) $saved->text),
            'code_changed' => null !== $saved && $saved->origin !== $prompt->text && !$adopted,
            'adopted' => $adopted,
        ];
    }

    /**
     * Les tâches qui envoient cette consigne, chacune avec l'ancre de sa fiche ; un usage qu'aucune
     * ne déclare y garde le sien.
     *
     * @return array<string, string>
     */
    private function tasksOf(Prompt $prompt): array
    {
        $titles = [];

        foreach ($prompt->purposes as $purpose) {
            $value = (string) $purpose->value;
            $tasks = array_filter($this->book->all(), static fn (Task $task): bool => $task->purpose === $purpose && $prompt->leavesWith($purpose, $task->name));

            foreach ($tasks as $task) {
                $titles[MapScreen::anchorOfTask($task->name)] = $task->title();
            }

            if ([] === $tasks) {
                $titles[MapScreen::anchorOfTask(MapScreen::keyOfPurpose($value))] = $this->names->name($value);
            }
        }

        return $titles;
    }

    private function at(PromptVersion $version): string
    {
        return $this->timing->moment($version->savedAt, $this->clock->now());
    }
}
