<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui a lancé le travail en cours, du plus extérieur au plus proche : la commande, puis le
 * message qu'elle traite, puis ce que l'application nomme à l'intérieur. La porte lit le plus
 * proche au départ de chaque appel et l'écrit au journal.
 *
 * Le paquet pose lui-même la commande, le message et la page ; l'application nomme ce qui n'est
 * aucun des trois (un geste appelé directement, une recherche) avec {@see during()}, et précise le
 * cas d'un déclencheur qui en a plusieurs avec {@see mark()}.
 */
final class Origins
{
    /** @var list<Origin> */
    private array $stack = [];

    /**
     * Fait un travail sous ce nom, puis rend la main à ce qui l'enveloppait, même s'il échoue.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function during(string $name, callable $work, ?string $case = null): mixed
    {
        $entered = $this->enter($name, $case);

        try {
            return $work();
        } finally {
            if ($entered) {
                $this->leave();
            }
        }
    }

    /**
     * Ouvre un travail : son parent est le travail qui l'enveloppe, sauf parent donné (le travail
     * qui a envoyé un message reçu d'une file).
     *
     * @return bool faux quand le nom est vide : rien ne s'ouvre, et rien ne sera à refermer
     */
    public function enter(string $name, ?string $case = null, ?string $parent = null, bool $received = false): bool
    {
        $name = Origin::bounded($name);

        if (null === $name) {
            return false;
        }

        $this->stack[] = new Origin(
            $name,
            Origin::bounded($case, Origin::CASE_LENGTH),
            $received ? Origin::bounded($parent) : (Origin::bounded($parent) ?? $this->current()?->name),
        );

        return true;
    }

    public function leave(): void
    {
        array_pop($this->stack);
    }

    /**
     * Précise le cas du travail en cours : « place_change » pour un réveil venu d'un changement de lieu.
     */
    public function mark(?string $case): void
    {
        $last = array_key_last($this->stack);

        if (null !== $last) {
            $this->stack[$last] = $this->stack[$last]->withCase($case);
        }
    }

    /**
     * Le travail le plus proche, ou nul quand rien n'est ouvert.
     *
     * @phpstan-impure
     */
    public function current(): ?Origin
    {
        $last = array_key_last($this->stack);

        return null === $last ? null : $this->stack[$last];
    }

    /**
     * Oublie tout : entre deux requêtes d'un même processus, rien ne doit rester ouvert.
     */
    public function reset(): void
    {
        $this->stack = [];
    }
}
