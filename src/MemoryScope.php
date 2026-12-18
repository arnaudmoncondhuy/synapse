<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Pour qui une note de l'assistant vaut.
 */
enum MemoryScope: string
{
    /** Pour la personne seule, dans tous ses fils. */
    case Person = 'person';

    /** Pour le sujet du fil : tout fil ouvert sur ce sujet la relit, quelle que soit la personne. */
    case Subject = 'subject';

    /**
     * La portée nommée par le modèle, ou nulle quand le nom n'en est pas une.
     */
    public static function named(string $name): ?self
    {
        return self::tryFrom(strtolower(trim($name)));
    }

    public function label(): string
    {
        return match ($this) {
            self::Person => 'pour vous',
            self::Subject => 'pour ce sujet',
        };
    }
}
