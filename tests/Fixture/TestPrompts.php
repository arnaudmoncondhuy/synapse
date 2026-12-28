<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Prompt;
use ArnaudMoncondhuy\Synapse\PromptList;
use ArnaudMoncondhuy\Synapse\PromptVariable;

/**
 * Les consignes d'une application d'essai : celle de la discussion, en deux morceaux.
 */
final class TestPrompts implements PromptList
{
    public const string TEXT = "Tu aides {{ prenom }} à ranger ses notes.\nPour en garder une, appelle garder_note.";

    public function __construct(
        private readonly string $text = self::TEXT,
    ) {
    }

    public function prompts(): iterable
    {
        yield new Prompt(
            'discussion',
            'Consigne de la discussion',
            $this->text,
            TestPurpose::Chat,
            variables: [new PromptVariable('prenom', 'le prénom de la personne', 'Camille'), new PromptVariable('faits', 'ce que l\'on sait d\'elle', 'Elle habite à la campagne.')],
            keeps: ['garder_note'],
            advice: 'jouer le banc d\'essai.',
        );
        yield new Prompt('discussion.rappel', 'Rappel d\'une note ouverte', 'Une note est ouverte à l\'écran.', TestPurpose::Chat, when: 'quand une note est ouverte');
    }
}
