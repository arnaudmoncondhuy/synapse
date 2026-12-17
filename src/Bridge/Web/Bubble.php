<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

/**
 * Un message tel que la page le montre : qui parle, ce qu'il dit, et ce qu'il a joint.
 */
final readonly class Bubble
{
    public const string MINE = 'user';

    public const string THEIRS = 'assistant';

    /**
     * @param string           $html  le texte prêt pour la page, déjà échappé
     * @param list<BubbleFile> $files les fichiers joints
     */
    public function __construct(
        public string $role,
        public string $html,
        public array $files,
        public \DateTimeImmutable $at,
    ) {
    }

    public function mine(): bool
    {
        return self::MINE === $this->role;
    }
}
