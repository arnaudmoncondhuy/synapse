<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un geste qu'un agent propose et qu'une personne doit accorder ou refuser.
 *
 * Tant que la décision n'est pas rendue, le travail attend. Un travail n'attend qu'une
 * décision à la fois.
 */
final readonly class Approval
{
    /**
     * @param int                  $request   le rang, dans le fil, de la ligne qui demande l'accord : il
     *                                        désigne cette demande-là, et aucune autre du même travail
     * @param string               $tool      l'outil que l'agent veut appeler
     * @param array<string, mixed> $arguments avec quoi il veut l'appeler
     * @param ?string              $gesture   le geste dit en clair, quand l'outil sait le dire
     * @param \DateTimeImmutable   $expiresAt l'heure après laquelle, sans décision, le travail est annulé
     */
    public function __construct(
        public string $runId,
        public string $threadId,
        public int $request,
        public string $tool,
        public array $arguments,
        public \DateTimeImmutable $requestedAt,
        public \DateTimeImmutable $expiresAt,
        public ?string $gesture = null,
    ) {
    }
}
