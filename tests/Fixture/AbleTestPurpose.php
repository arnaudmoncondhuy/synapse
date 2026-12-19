<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\LabelledPurpose;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\Role;

/**
 * Des usages qui disent ce dont leur modèle a besoin : écouter un vocal, regarder une vidéo.
 */
enum AbleTestPurpose: string implements LabelledPurpose, NeedsAbilities
{
    case Listen = 'listen';
    case Watch = 'watch';
    case Plain = 'plain';

    public function role(): Role
    {
        return match ($this) {
            self::Listen => Role::Standard,
            self::Watch, self::Plain => Role::Light,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Listen => 'Écouter un vocal',
            self::Watch => 'Regarder une vidéo',
            self::Plain => 'Trier une note',
        };
    }

    public function needs(): array
    {
        return match ($this) {
            self::Listen => [self::AUDIO],
            self::Watch => [self::VIDEO, self::IMAGE],
            self::Plain => [],
        };
    }
}
