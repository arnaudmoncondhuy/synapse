<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Fence;

/**
 * Une question que l'assistant pose à la personne par l'outil `ask_person`, et les réponses
 * probables qu'il lui propose.
 */
final class PersonQuestion
{
    public const string TOOL = 'ask_person';

    /** Les réponses proposées en boutons, au plus. */
    public const int CHOICES = 4;

    /** La longueur d'une réponse proposée, au plus. */
    public const int CHOICE_LENGTH = 80;

    /**
     * Les réponses proposées d'un appel, telles que la page peut les montrer : du texte, sans
     * doublon, ni vide, ni trop long, ni autre que ce qui s'y lit, et pas plus que permis.
     *
     * @return list<string>
     */
    public static function choicesOf(mixed $choices): array
    {
        $kept = [];

        foreach (\is_array($choices) ? $choices : [] as $choice) {
            $choice = \is_string($choice) ? trim($choice) : '';

            if ('' !== $choice && !Fence::disguises($choice) && mb_strlen($choice) <= self::CHOICE_LENGTH && !\in_array($choice, $kept, true)) {
                $kept[] = $choice;
            }
        }

        return \array_slice($kept, 0, self::CHOICES);
    }
}
