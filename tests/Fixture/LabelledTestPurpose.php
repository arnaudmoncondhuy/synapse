<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\LabelledPurpose;
use ArnaudMoncondhuy\Synapse\Role;

enum LabelledTestPurpose: string implements LabelledPurpose
{
    case Sorting = 'sorting';
    case Chat = 'chat';
    case Research = 'research';

    public function role(): Role
    {
        return match ($this) {
            self::Sorting => Role::Light,
            self::Chat => Role::Standard,
            self::Research => Role::Strong,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Sorting => 'Trier une note',
            self::Chat => 'Répondre dans la discussion',
            self::Research => 'Chercher en profondeur',
        };
    }
}
