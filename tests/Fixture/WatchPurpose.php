<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Stage;
use ArnaudMoncondhuy\Synapse\StagedPurpose;
use ArnaudMoncondhuy\Synapse\TwoStageWake;

/**
 * L'usage d'un réveil à deux étages d'essai : un tri léger, puis la réflexion.
 */
enum WatchPurpose: string implements StagedPurpose
{
    case Watch = 'watch';

    public function role(): Role
    {
        return Role::Standard;
    }

    public function stages(): array
    {
        return [new Stage(TwoStageWake::TRIAGE, Role::Light, label: 'Trier'), new Stage(TwoStageWake::THINKING, label: 'Réfléchir')];
    }
}
