<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\Facts;

/**
 * Ce que l'application fait aux faits quand une de ses sources change sous eux : une source
 * effacée pour de bon ne laisse son texte dans aucune preuve, fait fermé compris ; les faits
 * touchés se rendent, pour qu'elle les fasse revoir.
 */
final readonly class FactUpkeep
{
    public function __construct(
        private Facts $facts,
    ) {
    }

    /**
     * Une source effacée pour de bon : ses preuves gardent qu'elle a existé, plus son texte.
     *
     * @return list<Fact> les faits changés, déjà rangés
     */
    public function sourceErased(string $account, string $kind, string $source): array
    {
        return $this->rewritten($account, static fn (Evidence $proof): ?string => $kind === $proof->kind && $source === $proof->source && '' !== $proof->text ? '' : null);
    }

    /**
     * Les textes de preuves qui doivent changer, dans tous les faits du compte, fermés compris : un
     * message effacé, que des preuves recopient sans le désigner.
     *
     * @param \Closure(Evidence): ?string $change le nouveau texte d'une preuve, ou nul pour la laisser
     *
     * @return list<Fact> les faits changés, déjà rangés
     */
    public function rewritten(string $account, \Closure $change): array
    {
        $changed = [];

        foreach ($this->facts->ofAccount($account, closedToo: true) as $fact) {
            $after = $fact->withProofTexts($change);

            if ($after !== $fact) {
                $this->facts->save($after);
                $changed[] = $after;
            }
        }

        return $changed;
    }
}
