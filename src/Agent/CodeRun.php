<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Ce qu'un passage dans le bac à sable a donné ({@see CodeSandbox}).
 */
final readonly class CodeRun
{
    /** Le programme a dépassé le temps accordé. */
    public const string TIME = 'time';

    /** Le programme a demandé trop de mémoire. */
    public const string MEMORY = 'memory';

    /** Le programme a affiché trop de texte. */
    public const string OUTPUT = 'output';

    /**
     * @param string                                    $stdout  ce que le programme a affiché
     * @param string                                    $stderr  sa sortie d'erreur
     * @param string|null                               $stopped pourquoi il a été arrêté ({@see TIME}, {@see MEMORY}, {@see OUTPUT}) ; nul, il a fini seul
     * @param array<string, string>                     $files   le contenu des fichiers produits, par leur nom
     * @param list<array{name: string, reason: string}> $ignored les fichiers qui ne sont pas rendus, et pourquoi (« kind », « name » ou « size »)
     */
    public function __construct(
        public string $stdout,
        public string $stderr = '',
        public int $exitCode = 0,
        public ?string $stopped = null,
        public array $files = [],
        public array $ignored = [],
    ) {
    }
}
