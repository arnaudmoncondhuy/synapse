<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

/**
 * Ce qui sépare deux textes, ligne par ligne, pour qu'une personne le lise.
 */
final class TextDiff
{
    public const string SAME = 'same';
    public const string REMOVED = 'removed';
    public const string ADDED = 'added';

    /** Des lignes inchangées que l'on ne montre pas. */
    public const string SKIPPED = 'skipped';

    /** Combien de lignes inchangées entourent un changement. */
    private const int AROUND = 2;

    /** Au-delà, les lignes qui diffèrent se montrent en bloc : les comparer deux à deux coûterait trop. */
    private const int CELLS = 2_000_000;

    /**
     * Les lignes changées, avec celles qui les entourent ; aucune quand les textes sont les mêmes.
     *
     * @return list<array{kind: string, text: string}>
     */
    public static function between(string $before, string $after): array
    {
        if ($before === $after) {
            return [];
        }

        $old = explode("\n", $before);
        $new = explode("\n", $after);
        $start = 0;

        while (isset($old[$start], $new[$start]) && $old[$start] === $new[$start]) {
            ++$start;
        }

        $end = 0;

        while ($end < min(\count($old), \count($new)) - $start && $old[\count($old) - 1 - $end] === $new[\count($new) - 1 - $end]) {
            ++$end;
        }

        $head = \array_slice($old, 0, $start);
        $tail = 0 === $end ? [] : \array_slice($old, -$end);

        return self::shortened([
            ...self::lines(self::SAME, $head),
            ...self::middle(\array_slice($old, $start, \count($old) - $start - $end), \array_slice($new, $start, \count($new) - $start - $end)),
            ...self::lines(self::SAME, $tail),
        ]);
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     *
     * @return list<array{kind: string, text: string}>
     */
    private static function middle(array $old, array $new): array
    {
        $rows = \count($old);
        $columns = \count($new);

        if ($rows * $columns > self::CELLS) {
            return [...self::lines(self::REMOVED, $old), ...self::lines(self::ADDED, $new)];
        }

        // La plus longue suite de lignes communes, de chaque place jusqu'à la fin.
        $common = array_fill(0, $rows + 1, array_fill(0, $columns + 1, 0));

        for ($row = $rows - 1; $row >= 0; --$row) {
            for ($column = $columns - 1; $column >= 0; --$column) {
                $common[$row][$column] = $old[$row] === $new[$column] ? $common[$row + 1][$column + 1] + 1 : max($common[$row + 1][$column], $common[$row][$column + 1]);
            }
        }

        $lines = [];
        $row = $column = 0;

        while ($row < $rows || $column < $columns) {
            if ($row < $rows && $column < $columns && $old[$row] === $new[$column]) {
                $lines[] = ['kind' => self::SAME, 'text' => $old[$row++]];
                ++$column;
            } elseif ($column === $columns || $row < $rows && $common[$row + 1][$column] >= $common[$row][$column + 1]) {
                $lines[] = ['kind' => self::REMOVED, 'text' => $old[$row++]];
            } else {
                $lines[] = ['kind' => self::ADDED, 'text' => $new[$column++]];
            }
        }

        return $lines;
    }

    /**
     * @param list<array{kind: string, text: string}> $lines
     *
     * @return list<array{kind: string, text: string}>
     */
    private static function shortened(array $lines): array
    {
        $kept = [];

        foreach ($lines as $at => $line) {
            if (self::SAME !== $line['kind']) {
                for ($near = max(0, $at - self::AROUND); $near <= min(\count($lines) - 1, $at + self::AROUND); ++$near) {
                    $kept[$near] = true;
                }
            }
        }

        $shown = [];
        $skipping = false;

        foreach ($lines as $at => $line) {
            if (isset($kept[$at])) {
                $shown[] = $line;
                $skipping = false;
            } elseif (!$skipping) {
                $shown[] = ['kind' => self::SKIPPED, 'text' => ''];
                $skipping = true;
            }
        }

        return $shown;
    }

    /**
     * @param list<string> $texts
     *
     * @return list<array{kind: string, text: string}>
     */
    private static function lines(string $kind, array $texts): array
    {
        return array_map(static fn (string $text): array => ['kind' => $kind, 'text' => $text], $texts);
    }
}
