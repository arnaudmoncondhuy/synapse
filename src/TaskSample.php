<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'une tâche envoie au modèle, tel que l'application le montre : ce qui part, sa consigne, la
 * forme de réponse demandée, un exemple de message, et le dernier message parti. Tout est
 * facultatif ; rien n'est gardé par le paquet.
 */
final readonly class TaskSample
{
    /**
     * @param string|null $sends    ce qui part, en mots : « la note, ses pièces jointes, les lieux connus »
     * @param string|null $format   la forme de réponse demandée, un schéma JSON en texte par exemple
     * @param string|null $lastSent le dernier message parti, tel que l'application l'a gardé
     */
    public function __construct(
        public ?string $sends = null,
        public ?string $instructions = null,
        public ?string $format = null,
        public ?string $example = null,
        public ?string $lastSent = null,
        public ?\DateTimeImmutable $lastSentAt = null,
    ) {
    }
}
