<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\Trigger;
use ArnaudMoncondhuy\Synapse\TriggerKind;

/**
 * Ce qui sépare les tâches que l'application déclare de son code : sa crontab et ses messages.
 * Un test de l'application s'en sert pour que l'onglet « Tâches » ne dise jamais autre chose que
 * ce que le code fait :
 *
 *     self::assertSame([], TaskCheck::againstCrontab($book->all(), file_get_contents('crontab'), withoutAi: ['cache:pool:prune']));
 *
 * Chaque écart est une phrase en français ; une liste vide veut dire que tout colle.
 */
final class TaskCheck
{
    /**
     * Les écarts avec la crontab : une horloge déclarée qu'aucune ligne ne lance, ou à une autre
     * heure ; une ligne qui ne lance aucune tâche déclarée sans être dite sans IA ; une commande
     * dite sans IA qu'aucune ligne ne lance ; une tâche que le paquet fait passer et qu'une ligne
     * lancerait une seconde fois.
     *
     * Une ligne lance une tâche quand la commande que son déclencheur nomme s'y trouve, mot pour
     * mot. Seules les horloges en expression cron se comparent à l'heure près ; un intervalle n'a
     * à se retrouver que dans une ligne.
     *
     * @param iterable<Task> $tasks     les tâches déclarées
     * @param list<string>   $withoutAi les commandes de la crontab qui n'appellent pas l'IA
     * @param list<string>   $runners   les noms des tâches que `synapse:tasks:run` fait passer
     *
     * @return list<string>
     */
    public static function againstCrontab(iterable $tasks, string $crontab, array $withoutAi = [], array $runners = []): array
    {
        $lines = self::lines($crontab);
        $faults = [];
        $claimed = [];

        foreach ($tasks as $task) {
            foreach ($task->clockTriggers() as $trigger) {
                if (null === $trigger->command) {
                    continue;
                }

                $matching = array_keys(array_filter($lines, static fn (array $line): bool => self::runs($line['command'], (string) $trigger->command)));

                foreach ($matching as $index) {
                    $claimed[$index] = true;
                }

                if (\in_array($task->name, $runners, true)) {
                    if ([] !== $matching) {
                        $faults[] = \sprintf('La tâche « %s » passe par synapse:tasks:run : la ligne « %s » de la crontab la ferait passer une seconde fois.', $task->name, $lines[$matching[0]]['raw']);
                    }

                    continue;
                }

                if ([] === $matching) {
                    $faults[] = \sprintf('La tâche « %s » dit que la crontab lance « %s »%s, mais aucune ligne ne le fait.', $task->name, $trigger->command, null === $trigger->cron ? '' : ' ('.$trigger->cron.')');

                    continue;
                }

                if (null !== $trigger->cron && [] === array_filter($matching, static fn (int $index): bool => $lines[$index]['expression'] === $trigger->cron)) {
                    $faults[] = \sprintf('La tâche « %s » dit que « %s » passe à « %s », mais la crontab la lance à « %s ».', $task->name, $trigger->command, $trigger->cron, $lines[$matching[0]]['expression']);
                }
            }
        }

        foreach ($withoutAi as $command) {
            $matching = array_keys(array_filter($lines, static fn (array $line): bool => self::runs($line['command'], $command)));

            if ([] === $matching) {
                $faults[] = \sprintf('« %s » est dite sans IA, mais aucune ligne de la crontab ne la lance.', $command);
            }

            foreach ($matching as $index) {
                $claimed[$index] = true;
            }
        }

        foreach ($lines as $index => $line) {
            if (!isset($claimed[$index])) {
                $faults[] = \sprintf('La ligne « %s » de la crontab ne lance aucune tâche déclarée : déclarez sa tâche, ou dites sa commande sans IA.', $line['raw']);
            }
        }

        return $faults;
    }

    /**
     * Les écarts avec les messages de l'application : un événement déclaré qui nomme une classe
     * qui n'existe pas, un message qu'aucune tâche ne déclare sans être dit sans IA, un message dit
     * sans IA que l'application n'a pas.
     *
     * @param iterable<Task> $tasks     les tâches déclarées
     * @param list<string>   $messages  les messages de l'application, par le nom de leur classe
     * @param list<string>   $withoutAi les messages qui n'appellent pas l'IA
     *
     * @return list<string>
     */
    public static function againstMessages(iterable $tasks, array $messages, array $withoutAi = []): array
    {
        $faults = [];
        $declared = [];

        foreach ($tasks as $task) {
            foreach ($task->triggers as $trigger) {
                if (TriggerKind::Event !== $trigger->kind || null === $trigger->event) {
                    continue;
                }

                $declared[$trigger->event] = true;

                if (str_contains($trigger->event, '\\') && !class_exists($trigger->event)) {
                    $faults[] = \sprintf('La tâche « %s » est lancée par « %s », une classe qui n\'existe pas.', $task->name, $trigger->event);
                }
            }
        }

        foreach ($messages as $message) {
            if (!isset($declared[$message]) && !\in_array($message, $withoutAi, true)) {
                $faults[] = \sprintf('Le message « %s » ne lance aucune tâche déclarée : déclarez sa tâche, ou dites-le sans IA.', $message);
            }
        }

        foreach ($withoutAi as $message) {
            if (!\in_array($message, $messages, true)) {
                $faults[] = \sprintf('Le message « %s » est dit sans IA, mais l\'application ne l\'a pas.', $message);
            }
        }

        return $faults;
    }

    /**
     * Les lignes qui lancent une commande, sans les commentaires ni les variables.
     *
     * @return list<array{expression: string, command: string, raw: string}>
     */
    private static function lines(string $crontab): array
    {
        $lines = [];

        foreach (preg_split('/\R/', $crontab) ?: [] as $raw) {
            $line = trim($raw);

            if ('' === $line || str_starts_with($line, '#') || 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*\s*=/', $line)) {
                continue;
            }

            if (1 === preg_match('/^(@[a-z]+)\s+(.+)$/', $line, $found)) {
                $lines[] = ['expression' => Trigger::MACROS[$found[1]] ?? $found[1], 'command' => $found[2], 'raw' => $line];

                continue;
            }

            $fields = preg_split('/\s+/', $line, 6) ?: [];

            if (6 === \count($fields)) {
                $lines[] = ['expression' => implode(' ', \array_slice($fields, 0, 5)), 'command' => $fields[5], 'raw' => $line];
            }
        }

        return $lines;
    }

    /**
     * Si la ligne lance cette commande : la commande s'y trouve entière, entre deux espaces ou au bout.
     */
    private static function runs(string $line, string $command): bool
    {
        return 1 === preg_match('/(^|\s)'.preg_quote(trim($command), '/').'(\s|$)/', $line);
    }
}
