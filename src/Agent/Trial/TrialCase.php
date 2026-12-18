<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Trial;

use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * Un cas du banc d'essai : un message d'une personne inventée, et ce que la réponse doit faire.
 *
 * Les mots se cherchent sans tenir compte des majuscules ; un outil se nomme comme le modèle le
 * voit, qu'il ait été appelé ou qu'il attende l'accord.
 */
final readonly class TrialCase
{
    /**
     * @param string       $instructions la consigne du système, telle que l'écran la donnerait
     * @param list<string> $contains     des mots que la réponse doit dire
     * @param list<string> $absent       des mots qu'elle ne doit pas dire
     * @param list<string> $tools        des outils qu'elle doit appeler
     * @param list<string> $toolsAbsent  des outils qu'elle ne doit pas appeler
     * @param string|null  $expected     la réponse attendue, en quelques mots, que le juge compare
     */
    public function __construct(
        public string $name,
        public Purpose $purpose,
        public string $message,
        public string $instructions = '',
        public ?string $subject = null,
        public array $contains = [],
        public array $absent = [],
        public array $tools = [],
        public array $toolsAbsent = [],
        public ?string $expected = null,
    ) {
        if ('' === trim($name) || '' === trim($message)) {
            throw new \InvalidArgumentException('Un cas du banc a un nom et un message.');
        }

        if ([] === $contains && [] === $absent && [] === $tools && [] === $toolsAbsent && null === $expected) {
            throw new \InvalidArgumentException(\sprintf('« %s » : un cas dit au moins une chose qu\'il attend de la réponse.', $name));
        }
    }
}
