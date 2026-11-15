<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où vivent les notes des agents, rangées par carnet.
 *
 * Un carnet est ce que partagent les fils d'un même agent, d'une même personne ou d'un même
 * sujet : le moteur compose son nom, le magasin le garde sans l'interpréter.
 */
interface NoteStore
{
    /**
     * Les notes d'un carnet, par ordre de nom.
     *
     * @return list<Note>
     */
    public function notes(string $notebook): array;

    public function note(string $notebook, string $name): ?Note;

    /**
     * Écrit une note, ou remplace celle qui porte déjà ce nom.
     */
    public function write(string $notebook, Note $note): void;

    public function remove(string $notebook, string $name): void;
}
