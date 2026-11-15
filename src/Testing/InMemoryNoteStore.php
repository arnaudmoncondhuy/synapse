<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Note;
use ArnaudMoncondhuy\Synapse\NoteStore;

/**
 * Des carnets de notes qui ne durent que le temps du processus, pour éprouver un agent sans base.
 */
final class InMemoryNoteStore implements NoteStore
{
    /** @var array<string, array<string, Note>> */
    private array $notebooks = [];

    public function notes(string $notebook): array
    {
        $notes = $this->notebooks[$notebook] ?? [];
        ksort($notes);

        return array_values($notes);
    }

    public function note(string $notebook, string $name): ?Note
    {
        return $this->notebooks[$notebook][$name] ?? null;
    }

    public function write(string $notebook, Note $note): void
    {
        $this->notebooks[$notebook][$note->name] = $note;
    }

    public function remove(string $notebook, string $name): void
    {
        unset($this->notebooks[$notebook][$name]);
    }
}
