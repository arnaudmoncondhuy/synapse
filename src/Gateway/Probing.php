<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

/**
 * L'usage sous lequel s'écrivent au journal les essais des modèles faits par le contrôle des
 * réglages : leur dépense reste visible, à part de celle de l'application.
 *
 * @internal
 */
enum Probing: string implements Purpose
{
    case Doctor = 'synapse:doctor';

    public function role(): Role
    {
        return Role::Light;
    }
}
