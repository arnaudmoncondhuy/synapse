<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une recherche par les mots dans des conversations chiffrées : la base ne sait pas les lire. Une
 * liste vide laisserait croire que rien ne correspond.
 */
final class SearchClosed extends \LogicException
{
    public const string MESSAGE = 'Les conversations sont chiffrées : elles ne se cherchent pas par leurs mots.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
