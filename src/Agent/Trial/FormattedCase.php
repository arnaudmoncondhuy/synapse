<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Trial;

use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * Un cas du banc pour un appel à format fixe : un appel de l'application ({@see \ArnaudMoncondhuy\Synapse\TrialCall},
 * nommé par `$call`), ou un appel écrit dans le cas lui-même — une consigne, un message et le
 * schéma JSON de la réponse —, et ce que chaque champ rendu doit valoir.
 */
final readonly class FormattedCase
{
    /**
     * @param array<string, mixed>      $input  ce que l'appel de l'application reçoit
     * @param array<string, mixed>|null $format le schéma JSON de la réponse d'un appel écrit dans le cas
     * @param list<FieldExpectation>    $fields
     */
    public function __construct(
        public string $name,
        public array $fields,
        public ?string $call = null,
        public array $input = [],
        public ?Purpose $purpose = null,
        public string $instructions = '',
        public string $message = '',
        public ?array $format = null,
    ) {
        if ('' === trim($name)) {
            throw new \InvalidArgumentException('Un cas a un nom.');
        }

        if ((null === $call) === (null === $purpose || null === $format)) {
            throw new \InvalidArgumentException(\sprintf('« %s » : un cas nomme un appel de l\'application, ou donne un usage, un message et un format.', $name));
        }

        if ([] === $fields) {
            throw new \InvalidArgumentException(\sprintf('« %s » : un cas dit ce que doit valoir au moins un champ.', $name));
        }
    }
}
