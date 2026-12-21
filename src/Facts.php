<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les faits que l'assistant sait. Rien ne s'y efface : un fait qui ne vaut plus se ferme
 * ({@see Fact::closed()}) et se garde, avec son histoire.
 */
interface Facts
{
    /**
     * Range un fait, ou remplace celui qui porte son identifiant : l'identifiant est celui que
     * l'application a choisi, et un fait repris d'ailleurs garde le sien.
     */
    public function save(Fact $fact): void;

    /** Un fait, même fermé ou écarté. */
    public function get(string $id): ?Fact;

    /**
     * Les faits d'un compte — les siens, et ceux qu'il a retenus pour un sujet —, du plus ancien au
     * plus récent : un fait garde sa place quand il est revu. Seulement ceux qui valent encore,
     * sauf demande des faits fermés aussi.
     *
     * @return list<Fact>
     */
    public function ofAccount(string $account, bool $closedToo = false): array;

    /**
     * Ce qu'une réponse relit : les faits qui valent, de la personne et du sujet du fil, sans ceux
     * qu'elle a écartés, les plus récents d'abord.
     *
     * @return list<Fact>
     */
    public function recall(?string $account, ?string $subject, int $limit): array;

    /**
     * Un fait qui vaut encore et dit la même chose, à la casse et aux espaces près : pour la personne
     * de ce compte, ou pour ce sujet. Un fait que la personne a écarté passe avant les autres.
     */
    public function saying(string $statement, ?string $account, ?string $subject = null): ?Fact;
}
