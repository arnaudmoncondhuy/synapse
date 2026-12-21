<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où se rangent les questions laissées aux personnes. Une question fermée ne se rouvre pas.
 */
interface Questions
{
    public function add(Question $question): void;

    public function get(string $id): ?Question;

    /**
     * @return list<Question> les questions ouvertes du compte, remises à plus tard comprises, de la plus ancienne à la plus récente
     */
    public function open(string $account): array;

    /**
     * @return list<Question> les dernières questions du compte, ouvertes ou fermées, de la plus récente à la plus ancienne
     */
    public function latest(string $account, int $limit): array;

    /**
     * Remet à plus tard une question ouverte : faux si elle ne l'est plus.
     */
    public function postpone(string $id, \DateTimeImmutable $until): bool;

    /**
     * Ferme une question ouverte, par une écriture qui ne vaut que si elle l'est encore : faux si
     * une autre fermeture est passée avant.
     */
    public function close(string $id, QuestionClosing $as, \DateTimeImmutable $at, ?string $answer = null, ?string $why = null): bool;

    /**
     * Ferme comme expirées les questions ouvertes posées avant ce moment.
     *
     * @return int combien
     */
    public function expire(\DateTimeImmutable $askedBefore, \DateTimeImmutable $at): int;
}
