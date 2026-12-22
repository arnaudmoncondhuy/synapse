<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\WebSource;

/**
 * Un message tel que la page le montre : qui parle, ce qu'il dit, ce qu'il a joint, et pour une
 * réponse, les outils appelés pour la faire.
 */
final readonly class Bubble
{
    public const string MINE = 'user';

    public const string THEIRS = 'assistant';

    /** Un geste que la personne a accepté ou refusé. */
    public const string GESTURE = 'gesture';

    /**
     * @param string           $html     le texte prêt pour la page, déjà échappé ; pour un geste, sa
     *                                   description en toutes lettres, que le gabarit échappe
     * @param list<BubbleFile> $files    les fichiers joints
     * @param list<TraceLine>  $trace    les outils appelés pour cette réponse, dans l'ordre
     * @param list<string>     $choices  les réponses qu'elle propose à la personne, en boutons
     * @param bool|null        $decided  pour un geste : accepté ou refusé
     * @param string|null      $run      pour une réponse, le tour qui l'a faite
     * @param string           $text     le texte tel qu'il s'écrit, en Markdown pour une réponse
     * @param list<WebSource>  $sources  pour une réponse, les pages trouvées en cherchant sur internet
     * @param string|null      $id       le message du fil qu'elle montre
     * @param string|null      $spoken   pour une réponse, la phrase qu'elle dit à voix haute
     * @param bool             $posted   pour une réponse, vrai quand l'application l'a écrite elle-même
     * @param array<mixed>     $data     les données que l'application a jointes au message
     * @param bool             $dictated pour un message de la personne, vrai quand elle l'a dicté
     * @param bool             $voiced   pour une réponse, vrai quand le son de la phrase dite est gardé
     */
    public function __construct(
        public string $role,
        public string $html,
        public array $files,
        public \DateTimeImmutable $at,
        public array $trace = [],
        public array $choices = [],
        public ?bool $decided = null,
        public ?string $run = null,
        public string $text = '',
        public array $sources = [],
        public ?string $id = null,
        public ?string $spoken = null,
        public bool $posted = false,
        public array $data = [],
        public bool $dictated = false,
        public bool $voiced = false,
    ) {
    }

    public function mine(): bool
    {
        return self::MINE === $this->role;
    }
}
