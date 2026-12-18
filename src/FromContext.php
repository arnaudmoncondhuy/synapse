<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un paramètre d'outil que le modèle ne choisit pas : il vient du contexte de la réponse — la
 * personne, le sujet du fil, le fil lui-même. Le modèle ne le voit pas dans la description de
 * l'outil, et une valeur qu'il donnerait quand même est remplacée.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final readonly class FromContext
{
    public const string ACCOUNT = 'account';

    public const string SUBJECT = 'subject';

    public const string CONVERSATION = 'conversation';

    /**
     * @param self::ACCOUNT|self::SUBJECT|self::CONVERSATION $field
     */
    public function __construct(
        public string $field,
    ) {
    }
}
