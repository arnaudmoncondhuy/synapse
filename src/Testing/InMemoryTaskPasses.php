<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\TaskPass;
use ArnaudMoncondhuy\Synapse\TaskPasses;

/**
 * Les passages des tâches déclarées, gardés en mémoire, pour les tests d'une application.
 */
final class InMemoryTaskPasses implements TaskPasses
{
    /** @var array<string, TaskPass> */
    private array $passes = [];

    public function claim(string $task, \DateTimeImmutable $slot, \DateTimeImmutable $at): bool
    {
        $key = $task.'@'.$slot->getTimestamp();

        if (isset($this->passes[$key])) {
            return false;
        }

        $this->passes[$key] = new TaskPass($key, $task, $slot, $at);

        return true;
    }

    public function finish(string $task, \DateTimeImmutable $slot, bool $succeeded): void
    {
        $key = $task.'@'.$slot->getTimestamp();

        if (isset($this->passes[$key])) {
            $known = $this->passes[$key];
            $this->passes[$key] = new TaskPass($known->id, $known->task, $known->slot, $known->at, $succeeded);
        }
    }

    public function last(string $task): ?TaskPass
    {
        $last = null;

        foreach ($this->passes as $pass) {
            if ($pass->task === $task && (null === $last || $pass->slot > $last->slot)) {
                $last = $pass;
            }
        }

        return $last;
    }
}
