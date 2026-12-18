<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

/**
 * Un message tel que la page le montre : qui parle, ce qu'il dit, ce qu'il a joint, et pour une
 * réponse, les outils appelés pour la faire.
 */
final readonly class Bubble
{
    public const string MINE = 'user';

    public const string THEIRS = 'assistant';

    /**
     * @param string           $html  le texte prêt pour la page, déjà échappé
     * @param list<BubbleFile> $files les fichiers joints
     * @param list<TraceLine>  $trace les outils appelés pour cette réponse, dans l'ordre
     */
    public function __construct(
        public string $role,
        public string $html,
        public array $files,
        public \DateTimeImmutable $at,
        public array $trace = [],
    ) {
    }

    public function mine(): bool
    {
        return self::MINE === $this->role;
    }
}
