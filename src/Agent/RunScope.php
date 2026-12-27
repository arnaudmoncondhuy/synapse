<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * La réponse en cours, pour les outils qui ont besoin de savoir à quel usage et pour qui ils
 * travaillent. Hors d'une réponse, elle est vide.
 */
final class RunScope
{
    private ?Purpose $purpose = null;

    private ?CallContext $context = null;

    /** @var \Fiber<mixed, mixed, mixed, mixed>|null le travail dont les étapes sortent */
    private ?\Fiber $told = null;

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function during(Purpose $purpose, CallContext $context, \Closure $work): mixed
    {
        [$previousPurpose, $previousContext] = [$this->purpose, $this->context];
        [$this->purpose, $this->context] = [$purpose, $context];

        try {
            return $work();
        } finally {
            [$this->purpose, $this->context] = [$previousPurpose, $previousContext];
        }
    }

    /**
     * Le même travail pour une autre personne, l'usage en cours gardé : de quoi lister les outils
     * qu'elle verrait, hors de toute réponse.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function as(CallContext $context, \Closure $work): mixed
    {
        $previous = $this->context;
        $this->context = $context;

        try {
            return $work();
        } finally {
            $this->context = $previous;
        }
    }

    /**
     * Le même travail que {@see during()}, dont chaque étape dite par {@see say()} sort aussitôt : il
     * attend, hors de la portée, que l'appelant en ait fait quelque chose.
     *
     * @param \Closure(): mixed $work
     *
     * @return \Generator<int, Step>
     */
    public function stepping(Purpose $purpose, CallContext $context, \Closure $work): \Generator
    {
        $fiber = new \Fiber($work);
        $advance = fn (\Closure $go): mixed => $this->during($purpose, $context, function () use ($fiber, $go): mixed {
            $previous = $this->told;
            $this->told = $fiber;

            try {
                return $go();
            } finally {
                $this->told = $previous;
            }
        });

        try {
            $step = $advance($fiber->start(...));

            while (!$fiber->isTerminated()) {
                if ($step instanceof Step) {
                    yield $step;
                }

                $step = $advance($fiber->resume(...));
            }
        } finally {
            // Un travail laissé là se défait ici, et ne change pas la portée de ce qui suit.
            $kept = [$this->purpose, $this->context];
            unset($fiber, $advance);
            [$this->purpose, $this->context] = $kept;
        }
    }

    /**
     * Dit à la personne où en est l'outil en cours. Sans effet quand personne n'écoute ses étapes.
     */
    public function say(Step $step): void
    {
        if (null === $this->told || \Fiber::getCurrent() !== $this->told) {
            return;
        }

        $kept = [$this->purpose, $this->context];
        \Fiber::suspend($step);
        [$this->purpose, $this->context] = $kept;
    }

    public function purpose(): ?Purpose
    {
        return $this->purpose;
    }

    public function context(): ?CallContext
    {
        return $this->context;
    }
}
