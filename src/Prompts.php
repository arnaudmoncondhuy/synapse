<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les consignes de l'application, telles qu'elles partent : le texte enregistré dans les pages de
 * suivi quand il y en a un, sinon celui du code, avec ses variables remplies.
 *
 *     $consigne = $this->prompts->text('contact', ['prenom' => $prenom]);
 *
 * Chaque consigne se nomme d'elle-même auprès du {@see Brief} : la carte et la fiche de la tâche
 * disent ce qu'elle pèse, les longues variables à part.
 */
final class Prompts
{
    /** Au-delà, en signes, la valeur d'une variable se mesure à part de la phrase qui la porte. */
    private const int IN_A_PHRASE = 200;

    /** @var array<string, Prompt>|null */
    private ?array $prompts = null;

    /**
     * @param iterable<PromptList> $lists
     */
    public function __construct(
        private readonly iterable $lists,
        private readonly PromptStore $store,
        private readonly ?Brief $brief = null,
    ) {
    }

    /**
     * @return array<string, Prompt> par nom, dans l'ordre déclaré
     */
    public function all(): array
    {
        if (null === $this->prompts) {
            $prompts = [];

            foreach ($this->lists as $list) {
                foreach ($list->prompts() as $prompt) {
                    if (isset($prompts[$prompt->name])) {
                        throw new \LogicException(\sprintf('La consigne « %s » est déclarée deux fois.', $prompt->name));
                    }

                    $prompts[$prompt->name] = $prompt;
                }
            }

            $this->prompts = $prompts;
        }

        return $this->prompts;
    }

    public function find(string $name): ?Prompt
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * Les consignes que cette tâche envoie ; sans son nom, celles que tout l'usage envoie.
     *
     * @return list<Prompt>
     */
    public function of(Purpose $purpose, ?string $task = null): array
    {
        return array_values(array_filter($this->all(), static fn (Prompt $prompt): bool => $prompt->leavesWith($purpose, $task)));
    }

    /**
     * La dernière version enregistrée, qu'elle serve ou non ; nulle quand la consigne n'a jamais
     * changé, ou qu'elle est revenue au texte du code.
     */
    public function saved(Prompt $prompt): ?PromptVersion
    {
        $version = $this->store->current()[$prompt->name] ?? null;

        return null === $version?->text ? null : $version;
    }

    /**
     * Le texte qui sert, variables non remplies. Un texte enregistré qui pose une variable que le
     * code n'a plus ne sert pas : celui du code le remplace. Les blancs du bord restent ceux du code :
     * ils séparent ce morceau de ses voisins, et un écran ne les montre pas.
     */
    public function serving(Prompt $prompt): string
    {
        $text = $this->saved($prompt)?->text;

        if (null === $text || [] !== $prompt->faultsOf($text)) {
            return $prompt->text;
        }

        return substr($prompt->text, 0, \strlen($prompt->text) - \strlen(ltrim($prompt->text))).trim($text).substr($prompt->text, \strlen(rtrim($prompt->text)));
    }

    /**
     * La consigne à envoyer. Toutes les variables déclarées se donnent, même celles que le texte de
     * départ ne pose pas : une personne peut les y ajouter. Une valeur ne se relit pas : des
     * accolades qu'elle porte restent du texte.
     *
     * @param array<string, string|int|float|\Stringable> $values par nom de variable
     */
    public function text(string $name, array $values = []): string
    {
        $prompt = $this->find($name) ?? throw new \InvalidArgumentException(\sprintf('Aucune consigne ne se nomme « %s ».', $name));
        $declared = array_column($prompt->variables, 'name');

        if ([] !== $missing = array_diff($declared, array_keys($values))) {
            throw new \InvalidArgumentException(\sprintf('La consigne « %s » attend une valeur pour : %s.', $name, implode(', ', $missing)));
        }

        if ([] !== $unknown = array_diff(array_keys($values), $declared)) {
            throw new \InvalidArgumentException(\sprintf('La consigne « %s » ne déclare pas : %s.', $name, implode(', ', $unknown)));
        }

        $text = '';
        $phrase = '';

        foreach ($prompt->pieces($this->serving($prompt)) as $piece) {
            $variable = $piece['variable'];
            $value = null === $variable ? $piece['text'] : (string) $values[$variable->name];

            if (null === $variable || !$this->standsApart($value)) {
                $phrase .= $value;

                continue;
            }

            $text .= $this->named($prompt->label, $phrase).$this->named($variable->label, $value);
            $phrase = '';
        }

        return $text.$this->named($prompt->label, $phrase);
    }

    /**
     * Si une valeur se mesure à part : un bloc de plusieurs lignes, un long texte, ou un morceau déjà
     * nommé. Un prénom ou une date, eux, font partie de la phrase qui les porte.
     */
    private function standsApart(string $value): bool
    {
        return str_contains(trim($value), "\n") || mb_strlen($value) > self::IN_A_PHRASE || ($this->brief?->names($value) ?? false);
    }

    /**
     * Un morceau que l'application a nommé elle-même garde son nom : nommé deux fois, il compterait double.
     */
    private function named(string $label, string $text): string
    {
        return null === $this->brief || $this->brief->names($text) ? $text : $this->brief->part($label, $text);
    }
}
