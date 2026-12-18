<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un réveil : un moment où l'assistant regarde de lui-même, au nom d'une personne, et ne lui
 * écrit que si quelque chose mérite d'être dit.
 *
 * L'application dit pour qui il travaille, quand c'est l'heure, ce qu'il regarde et où va ce
 * qu'il dit ; le paquet le fait répondre, avec les droits de la personne, en lecture seule, et
 * inscrit chaque passage au journal des initiatives.
 */
interface Wake
{
    /**
     * Le nom stable du réveil, sous lequel le journal le range : de 1 à 64 caractères.
     */
    public function name(): string;

    /**
     * L'usage sous lequel il répond, ses plafonds et son modèle compris.
     */
    public function purpose(): Purpose;

    /**
     * Les comptes au nom de qui il peut travailler.
     *
     * @return iterable<string>
     */
    public function accounts(): iterable;

    /**
     * Si c'est l'heure, pour ce compte, d'après son dernier passage.
     */
    public function due(string $account, \DateTimeImmutable $now, ?\DateTimeImmutable $last): bool;

    /**
     * Sa consigne : ce qu'il cherche et ce qui mérite d'être dit.
     */
    public function instructions(): string;

    /**
     * Ce qu'il regarde ce coup-ci, en texte ; nul quand il n'y a rien à regarder, et rien ne part
     * au modèle.
     */
    public function brief(string $account, \DateTimeImmutable $now): ?string;

    /**
     * Remet à la personne ce que l'assistant a à lui dire : une notification, un message, une
     * note. Un échec ici s'inscrit au journal.
     */
    public function deliver(string $account, string $text, Initiative $initiative): void;
}
